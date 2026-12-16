<?php

declare(strict_types=1);

namespace App\Modules\Students\Actions;

use App\Core\Audit\ScopedActivity;
use App\Modules\Students\Exceptions\StudentConflictException;
use App\Modules\Students\Jobs\CommitStudentImportJob;
use App\Modules\Students\Models\StudentImportBatch;
use App\Modules\Students\Services\StudentScopeAuthorizer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

final class CommitStudentImportAction
{
    public function __construct(
        private readonly StudentScopeAuthorizer $authorizer,
    ) {}

    public function execute(
        Authenticatable $actor,
        string $actorUserId,
        string $batchId,
        ?string $idempotencyKey = null,
    ): StudentImportBatch {
        /** @var StudentImportBatch $batch */
        $batch = DB::connection('tenant')->transaction(function () use (
            $actor,
            $actorUserId,
            $batchId,
            $idempotencyKey
        ): StudentImportBatch {
            $trimmedKey = $idempotencyKey !== null ? trim($idempotencyKey) : null;
            if ($trimmedKey !== null && $trimmedKey !== '') {
                /** @var StudentImportBatch|null $existing */
                $existing = StudentImportBatch::query()
                    ->where('idempotency_key', $trimmedKey)
                    ->first();
                if ($existing !== null) {
                    $this->authorizer->authorizeBatch($actor, $existing->batch_id, 'students.student.import');

                    return $existing;
                }
            }

            /** @var StudentImportBatch $locked */
            $locked = StudentImportBatch::query()
                ->whereKey($batchId)
                ->lockForUpdate()
                ->firstOrFail();

            $batchInfo = $this->authorizer->authorizeBatch($actor, $locked->batch_id, 'students.student.import');

            if ($locked->status !== 'previewed') {
                throw new StudentConflictException(
                    "Import batch [{$locked->id}] has already been {$locked->status}.",
                    'import-already-committed',
                    409,
                );
            }

            $locked->status = 'queued';
            if ($trimmedKey !== null && $trimmedKey !== '') {
                $locked->idempotency_key = $trimmedKey;
            }
            $locked->save();

            ScopedActivity::log(
                'students',
                departmentScopeLabel: $batchInfo['managing_department_scope_label'],
                batchScopeLabel: $batchInfo['scope_label'],
            )
                ->event('student_import.committed')
                ->performedOn($locked)
                ->withProperties([
                    'import_batch_id' => $locked->id,
                    'target_batch_id' => $locked->batch_id,
                    'valid_rows' => $locked->valid_rows + $locked->warning_rows,
                ])
                ->log("Committed student import batch [{$locked->filename}].");

            CommitStudentImportJob::dispatch($locked->id, $actorUserId)->afterCommit();

            return $locked;
        });

        return $batch;
    }
}
