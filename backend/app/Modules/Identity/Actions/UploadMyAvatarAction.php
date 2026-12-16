<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Core\Audit\ScopedActivity;
use App\Core\Storage\Models\FileRecord;
use App\Core\Storage\Services\FileStorageService;
use App\Core\Tenancy\TenantContext;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AvatarImageProcessor;
use App\Modules\Identity\Services\UserAuditScopeResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class UploadMyAvatarAction
{
    public function __construct(
        private readonly FileStorageService $storageService,
        private readonly AvatarImageProcessor $imageProcessor,
        private readonly TenantContext $tenantContext,
        private readonly UserAuditScopeResolver $auditScopeResolver,
    ) {}

    public function execute(User $user, UploadedFile $file): User
    {
        $processed = $this->imageProcessor->process($file);
        $previousFileId = $user->avatar_file_id;
        $tenantId = $this->tenantContext->tenant()->id;

        // 1. Upload original + thumbnail to object storage BEFORE opening the DB transaction
        $staged = $this->storageService->uploadBytes(
            bytes: $processed['originalBytes'],
            originalName: $file->getClientOriginalName(),
            mimeType: $processed['originalMime'],
            category: 'avatar',
            disk: FileStorageService::DISK_PRIVATE,
            visibility: 'private',
        );

        $recordId = (string) Str::ulid();
        $thumbPath = sprintf('tenants/%s/avatar_thumb/%s', $tenantId, $recordId);

        try {
            Storage::disk(FileStorageService::DISK_HOT)->put($thumbPath, $processed['thumbnailBytes'], [
                'visibility' => 'private',
            ]);
        } catch (Throwable $e) {
            Storage::disk($staged['disk'])->delete($staged['path']);
            throw $e;
        }

        // 2. Persist FileRecord, User update, and audit log inside a short tenant transaction;
        //    compensate by deleting newly uploaded objects if the transaction rolls back.
        try {
            DB::connection('tenant')->transaction(function () use (
                $user,
                $staged,
                $recordId,
                $previousFileId,
                $tenantId
            ): void {
                $record = new FileRecord([
                    'owner_type' => 'user',
                    'owner_id' => $user->id,
                    'category' => 'avatar',
                    'disk' => $staged['disk'],
                    'path' => $staged['path'],
                    'original_name' => $staged['original_name'],
                    'mime_type' => $staged['mime_type'],
                    'size_bytes' => $staged['size_bytes'],
                    'checksum_sha256' => $staged['checksum_sha256'],
                    'visibility' => 'private',
                    'created_by' => $user->id,
                ]);
                $record->id = $recordId;
                $record->save();

                $user->avatar_file_id = $record->id;
                $user->save();

                if ($previousFileId !== null && $previousFileId !== $record->id) {
                    $previous = FileRecord::query()->find($previousFileId);
                    if ($previous !== null) {
                        $this->storageService->softDelete($previous);
                    }

                    $oldThumbPath = sprintf('tenants/%s/avatar_thumb/%s', $tenantId, $previousFileId);
                    DB::connection('tenant')->afterCommit(static function () use ($oldThumbPath): void {
                        Storage::disk(FileStorageService::DISK_HOT)->delete($oldThumbPath);
                    });
                }

                ScopedActivity::log('identity', subjectUserId: $user->id)
                    ->causedBy($user)
                    ->performedOn($user)
                    ->event('user.avatar_updated')
                    ->withProperties(array_merge(
                        $this->auditScopeResolver->resolveForUser($user),
                        [
                            'file_id' => $record->id,
                            'mime_type' => $record->mime_type,
                            'size_bytes' => $record->size_bytes,
                        ],
                    ))
                    ->log('Updated profile avatar');
            });
        } catch (Throwable $e) {
            Storage::disk($staged['disk'])->delete($staged['path']);
            Storage::disk(FileStorageService::DISK_HOT)->delete($thumbPath);
            throw $e;
        }

        return $user->fresh() ?? $user;
    }
}
