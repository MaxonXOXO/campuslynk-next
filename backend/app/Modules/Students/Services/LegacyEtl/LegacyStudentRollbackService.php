<?php

declare(strict_types=1);

namespace App\Modules\Students\Services\LegacyEtl;

use App\Core\Audit\AuditContext;
use App\Modules\Identity\Contracts\CreatesStudentUserContract;
use App\Modules\Students\Models\BatchEnrollment;
use App\Modules\Students\Models\EtlRun;
use App\Modules\Students\Models\Student;
use App\Modules\Students\Models\StudentImportBatch;
use App\Modules\Students\Models\StudentImportRow;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class LegacyStudentRollbackService
{
    public function __construct(
        private readonly CreatesStudentUserContract $identityCreator,
        private readonly AuditContext $auditContext,
    ) {}

    /**
     * Roll back all students, enrollments, import rows, and unactivated user accounts created by an ETL run.
     *
     * @return array{run_id: string, deleted_students: int}
     */
    public function execute(string $runId): array
    {
        /** @var EtlRun|null $run */
        $run = EtlRun::query()->find($runId);
        if ($run === null) {
            throw new RuntimeException("ETL run [{$runId}] was not found.");
        }

        if ($run->status === 'rolled_back') {
            throw new RuntimeException("ETL run [{$runId}] has already been rolled back.");
        }

        $this->auditContext->populate(
            actorUserId: null,
            impersonatorUserId: null,
            requestId: $run->id,
            source: 'console:etl:students:rollback',
        );

        try {
            $deletedCount = DB::connection('tenant')->transaction(function () use ($run): int {
                /** @var EtlRun $lockedRun */
                $lockedRun = EtlRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
                if ($lockedRun->status === 'rolled_back') {
                    throw new RuntimeException("ETL run [{$lockedRun->id}] has already been rolled back.");
                }

                $students = Student::query()
                    ->where('etl_run_id', $lockedRun->id)
                    ->lockForUpdate()
                    ->get();

                $studentIds = $students->pluck('id')->all();
                if ($studentIds !== []) {
                    $issuedRowsExist = StudentImportRow::query()
                        ->whereIn('created_student_id', $studentIds)
                        ->whereNotNull('credentials_issued_at')
                        ->exists();

                    if ($issuedRowsExist) {
                        throw new RuntimeException(
                            "Refusing rollback for run [{$lockedRun->id}]: temporary credentials have already been issued for one or more students."
                        );
                    }

                    $downstreamEnrollmentExists = BatchEnrollment::query()
                        ->whereIn('student_id', $studentIds)
                        ->whereRaw('is_active is false')
                        ->exists();

                    if ($downstreamEnrollmentExists) {
                        throw new RuntimeException(
                            "Refusing rollback for run [{$lockedRun->id}]: downstream enrollment history exists."
                        );
                    }

                    $totalEnrollments = BatchEnrollment::query()
                        ->whereIn('student_id', $studentIds)
                        ->count();

                    if ($totalEnrollments > count($studentIds)) {
                        throw new RuntimeException(
                            "Refusing rollback for run [{$lockedRun->id}]: multiple enrollment records exist."
                        );
                    }
                }

                $affectedImportBatchIds = StudentImportRow::query()
                    ->whereIn('created_student_id', $studentIds)
                    ->distinct()
                    ->pluck('batch_id')
                    ->all();

                $userIds = $students->pluck('user_id')->all();

                if ($studentIds !== []) {
                    StudentImportRow::query()->whereIn('created_student_id', $studentIds)->delete();
                    BatchEnrollment::query()->whereIn('student_id', $studentIds)->delete();
                    Student::query()->whereIn('id', $studentIds)->delete();
                }

                // Identity contract enforces the never-logged-in / no-credentials-issued guard itself.
                foreach ($userIds as $userId) {
                    $this->identityCreator->deleteUnactivatedStudentUser((string) $userId);
                }

                foreach ($affectedImportBatchIds as $importBatchId) {
                    /** @var StudentImportBatch|null $importBatch */
                    $importBatch = StudentImportBatch::query()->find($importBatchId);
                    if ($importBatch === null) {
                        continue;
                    }

                    $remaining = StudentImportRow::query()
                        ->where('batch_id', $importBatch->id)
                        ->where('status', 'created')
                        ->count();

                    if ($remaining === 0 && $importBatch->source === 'legacy_etl') {
                        $importBatch->delete();
                    } else {
                        $importBatch->forceFill([
                            'total_rows' => $remaining,
                            'valid_rows' => $remaining,
                            'created_count' => $remaining,
                        ])->save();
                    }
                }

                $lockedRun->forceFill([
                    'status' => 'rolled_back',
                    'rolled_back_at' => Carbon::now(),
                ])->save();

                return count($studentIds);
            });

            return [
                'run_id' => $run->id,
                'deleted_students' => $deletedCount,
            ];
        } finally {
            $this->auditContext->forget();
        }
    }
}
