<?php

declare(strict_types=1);

namespace App\Modules\Students\Actions;

use App\Modules\Students\Models\StudentImportBatch;
use App\Modules\Students\Services\StudentScopeAuthorizer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;

final class ListStudentImportsAction
{
    public function __construct(
        private readonly StudentScopeAuthorizer $authorizer,
    ) {}

    /**
     * @return Collection<int, StudentImportBatch>
     */
    public function execute(Authenticatable $actor, string $batchId): Collection
    {
        $this->authorizer->authorizeBatch($actor, $batchId, 'students.credentials.issue');

        return StudentImportBatch::query()
            ->where('batch_id', $batchId)
            ->withCount([
                'rows as issued_credentials_rows_count' => static function ($query): void {
                    $query->where('status', 'created')
                        ->whereNotNull('credentials_issued_at');
                },
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }
}
