<?php

declare(strict_types=1);

namespace App\Modules\Students\Actions;

use App\Core\Audit\Savepoint;
use App\Core\Audit\ScopedActivity;
use App\Modules\Identity\Contracts\CreatesStudentUserContract;
use App\Modules\Students\Exceptions\StudentConflictException;
use App\Modules\Students\Models\Student;
use App\Modules\Students\Models\StudentImportBatch;
use App\Modules\Students\Models\StudentImportRow;
use App\Modules\Students\Services\StudentScopeAuthorizer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

final class IssueBatchCredentialsAction
{
    private const int STALE_CLAIM_MINUTES = 5;

    public function __construct(
        private readonly StudentScopeAuthorizer $authorizer,
        private readonly CreatesStudentUserContract $studentUserCreator,
    ) {}

    /**
     * @return array{
     *     import_batch_id: string,
     *     issued_count: int,
     *     skipped_already_logged_in: int,
     *     failed_count: int,
     *     is_partial: bool,
     *     credentials: list<array{
     *         student_id: string,
     *         name: string,
     *         admission_number: string,
     *         registration_number: string,
     *         temporary_password: string,
     *         expires_at: string
     *     }>,
     *     failed_students: list<array{
     *         student_id: string,
     *         admission_number: string,
     *         registration_number: string,
     *         reason: string
     *     }>
     * }
     */
    public function execute(
        Authenticatable $actor,
        string $actorUserId,
        string $importBatchId,
        bool $reissue = false,
        ?int $ttlHours = null,
    ): array {
        if ($ttlHours !== null && ($ttlHours < 24 || $ttlHours > 336)) {
            throw new StudentConflictException(
                'Custom ttl_hours must be between 24 and 336 hours.',
                'invalid-ttl-hours',
                422,
            );
        }
        /** @var array{id: string, department_id: string, department_code: string, department_scope_label: string, managing_department_scope_label: string, scope_label: string, start_year: int, current_semester: int, home_path: string, managing_path: string, is_active: bool}|null $batchInfo */
        $batchInfo = null;

        // Phase 1: Short FOR UPDATE claim transaction
        /** @var StudentImportBatch $batch */
        $batch = DB::connection('tenant')->transaction(function () use (
            $actor,
            $importBatchId,
            $reissue,
            &$batchInfo
        ): StudentImportBatch {
            /** @var StudentImportBatch $locked */
            $locked = StudentImportBatch::query()
                ->whereKey($importBatchId)
                ->lockForUpdate()
                ->firstOrFail();

            $batchInfo = $this->authorizer->authorizeBatch($actor, $locked->batch_id, 'students.credentials.issue');

            if ($locked->status !== 'completed') {
                throw new StudentConflictException(
                    "Import batch [{$locked->id}] is [{$locked->status}]; credentials can only be issued after commit completes.",
                    'import-not-completed',
                    409,
                );
            }

            if ($locked->credentials_issued_at !== null && ! $reissue) {
                throw new StudentConflictException(
                    'Temporary credentials have already been issued for this batch. Pass reissue=true to rotate never-logged-in students.',
                    'credentials-already-issued',
                    409,
                );
            }

            $staleCutoff = Carbon::now()->subMinutes(self::STALE_CLAIM_MINUTES);
            if ($locked->credentials_issuing_at !== null && $locked->credentials_issuing_at->greaterThan($staleCutoff)) {
                throw new StudentConflictException(
                    'Credential issuance is already in progress for this batch.',
                    'credentials-issuance-in-progress',
                    409,
                );
            }

            $locked->forceFill([
                'credentials_issuing_at' => Carbon::now(),
            ])->save();

            return $locked;
        });

        $credentials = [];
        $failedStudents = [];
        $skippedAlreadyLoggedIn = 0;
        $fatalError = false;

        try {
            $query = StudentImportRow::query()
                ->where('batch_id', $batch->id)
                ->where('status', 'created')
                ->whereNotNull('created_student_id')
                ->orderBy('row_number');

            // Retry after partial failure rotates only rows without credentials_issued_at
            if (! $reissue) {
                $query->whereNull('credentials_issued_at');
            }

            $query->chunkById(50, function ($rows) use (
                &$credentials,
                &$failedStudents,
                &$skippedAlreadyLoggedIn,
                $ttlHours
            ): void {
                foreach ($rows as $row) {
                    /** @var Student|null $student */
                    $student = Student::query()->find($row->created_student_id);
                    if ($student === null) {
                        continue;
                    }

                    if (! $this->studentUserCreator->isEligibleForCredentialIssue($student->user_id)) {
                        $skippedAlreadyLoggedIn++;

                        continue;
                    }

                    $errorReason = null;
                    $issued = DB::connection('tenant')->transaction(function () use (
                        $row,
                        $student,
                        $ttlHours,
                        &$errorReason
                    ): ?array {
                        $result = Savepoint::attempt(
                            fn (): array => $this->studentUserCreator->issueTemporaryPassword($student->user_id, $ttlHours),
                            static function (Throwable $e) use (&$errorReason): null {
                                $errorReason = $e->getMessage() ?: 'Failed to issue temporary password.';

                                return null;
                            },
                        );

                        if ($result === null) {
                            return null;
                        }

                        $row->forceFill([
                            'credentials_issued_at' => Carbon::now(),
                        ])->save();

                        return $result;
                    });

                    if ($issued === null) {
                        $failedStudents[] = [
                            'student_id' => $student->id,
                            'admission_number' => $student->admission_number,
                            'registration_number' => $student->registration_number,
                            'reason' => $errorReason ?? 'Failed to issue temporary password.',
                        ];

                        continue;
                    }

                    $payload = $row->payload;
                    $credentials[] = [
                        'student_id' => $student->id,
                        'name' => (string) ($payload['name'] ?? $student->registration_number),
                        'admission_number' => $student->admission_number,
                        'registration_number' => $student->registration_number,
                        'temporary_password' => $issued['temporary_password'],
                        'expires_at' => $issued['expires_at'],
                    ];
                }
            });
        } catch (Throwable $e) {
            $fatalError = true;
            throw $e;
        } finally {
            // Phase 2: Short release/finalize transaction
            $allSucceeded = ! $fatalError && $failedStudents === [];
            $issuedCount = count($credentials);
            $failedCount = count($failedStudents);

            DB::connection('tenant')->transaction(static function () use (
                $importBatchId,
                $actorUserId,
                $reissue,
                $allSucceeded,
                $issuedCount,
                $skippedAlreadyLoggedIn,
                $failedCount,
                $ttlHours,
                $batchInfo
            ): void {
                /** @var StudentImportBatch|null $locked */
                $locked = StudentImportBatch::query()
                    ->whereKey($importBatchId)
                    ->lockForUpdate()
                    ->first();

                if ($locked === null) {
                    return;
                }

                $updates = [
                    'credentials_issuing_at' => null,
                ];

                if ($allSucceeded) {
                    $updates['credentials_issued_at'] = Carbon::now();
                    $updates['credentials_issued_by_user_id'] = $actorUserId;
                }

                $locked->forceFill($updates)->save();

                if ($issuedCount > 0 || $skippedAlreadyLoggedIn > 0 || $failedCount > 0) {
                    ScopedActivity::log(
                        'students',
                        departmentScopeLabel: $batchInfo['managing_department_scope_label'] ?? null,
                        batchScopeLabel: $batchInfo['scope_label'] ?? null,
                    )
                        ->event($reissue ? 'student_credentials.batch_reissued' : 'student_credentials.batch_issued')
                        ->performedOn($locked)
                        ->withProperties([
                            'import_batch_id' => $locked->id,
                            'reissue' => $reissue,
                            'issued_count' => $issuedCount,
                            'skipped_already_logged_in' => $skippedAlreadyLoggedIn,
                            'failed_count' => $failedCount,
                            'ttl_hours' => $ttlHours,
                        ])
                        ->log($reissue
                            ? 'Reissued temporary credentials for student import batch.'
                            : 'Issued temporary credentials for student import batch.');
                }
            });
        }

        return [
            'import_batch_id' => $batch->id,
            'issued_count' => count($credentials),
            'skipped_already_logged_in' => $skippedAlreadyLoggedIn,
            'failed_count' => count($failedStudents),
            'is_partial' => $failedStudents !== [],
            'credentials' => $credentials,
            'failed_students' => $failedStudents,
        ];
    }
}
