<?php

declare(strict_types=1);

namespace App\Modules\Students\Services\LegacyEtl;

use App\Core\Audit\AuditContext;
use App\Core\Audit\Savepoint;
use App\Modules\Identity\Contracts\CreatesStudentUserContract;
use App\Modules\Students\Models\BatchEnrollment;
use App\Modules\Students\Models\EtlRun;
use App\Modules\Students\Models\Student;
use App\Modules\Students\Models\StudentImportBatch;
use App\Modules\Students\Models\StudentImportRow;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

final class LegacyStudentCommitService
{
    private const int CHUNK_SIZE = 50;

    public function __construct(
        private readonly LegacyStudentDryRunService $dryRunService,
        private readonly CreatesStudentUserContract $identityCreator,
        private readonly AuditContext $auditContext,
    ) {}

    /**
     * @param  array<string, array{department_code: string, start_year: int, expected_semester: int}>  $classroomMap
     * @return array{
     *     ok: bool,
     *     preflight: array{
     *         ok: bool,
     *         errors: list<string>,
     *         checked_branches: list<string>,
     *         mapped_classrooms: int
     *     },
     *     report: array<string, mixed>|null
     * }
     */
    public function execute(PDO $sourcePdo, array $classroomMap): array
    {
        $plan = $this->dryRunService->buildPlan($sourcePdo, $classroomMap);

        if (! $plan['ok']) {
            return [
                'ok' => false,
                'preflight' => $plan['preflight'],
                'report' => null,
            ];
        }

        /** @var array<string, mixed> $dryReport */
        $dryReport = $plan['report'];
        /** @var array<string, int> $drySummary */
        $drySummary = $dryReport['summary'];
        /** @var list<array<string, mixed>> $creatableRows */
        $creatableRows = $plan['creatable_rows'];
        /** @var array<string, array{batch_id: string, department_id: string, department_code: string, start_year: int, current_semester: int}> $resolvedClassrooms */
        $resolvedClassrooms = $plan['resolved_classrooms'];

        /** @var EtlRun $run */
        $run = EtlRun::query()->create([
            'kind' => 'students',
            'source_tag' => 'console:etl:students',
            'status' => 'running',
            'total_source_rows' => $drySummary['total_source_rows'],
            'skipped_existing_count' => $drySummary['would_skip_existing'],
            'quarantined_count' => $drySummary['quarantined'],
            'cleared_fields_count' => $drySummary['cleared_fields_count'],
            'started_at' => Carbon::now(),
        ]);

        $this->auditContext->populate(
            actorUserId: null,
            impersonatorUserId: null,
            requestId: $run->id,
            source: 'console:etl:students',
        );

        $createdCount = 0;
        $skippedExistingCount = (int) $drySummary['would_skip_existing'];
        $failedRows = [];
        $createdByBranch = [];
        $createdByBatch = [];
        $createdByClassroom = [];
        $importBatchByClassroom = [];

        try {
            // Ensure one reusable StudentImportBatch per classroom referenced by creatable rows.
            $classroomsNeeded = array_values(array_unique(array_map(
                static fn (array $r): string => (string) $r['classroom_id'],
                $creatableRows,
            )));

            foreach ($classroomsNeeded as $classroomId) {
                $batchId = $resolvedClassrooms[$classroomId]['batch_id'];
                $importBatchByClassroom[$classroomId] = $this->findOrCreateClassroomImportBatch($classroomId, $batchId);
            }

            foreach (array_chunk($creatableRows, self::CHUNK_SIZE) as $chunk) {
                DB::connection('tenant')->transaction(function () use (
                    $chunk,
                    $run,
                    &$importBatchByClassroom,
                    &$createdCount,
                    &$skippedExistingCount,
                    &$failedRows,
                    &$createdByBranch,
                    &$createdByBatch,
                    &$createdByClassroom,
                ): void {
                    foreach ($chunk as $row) {
                        $admNo = (string) $row['admission_number'];
                        $classroomId = (string) $row['classroom_id'];
                        $importBatch = $importBatchByClassroom[$classroomId];

                        $errorReason = null;
                        $outcome = Savepoint::attempt(function () use ($row, $run, $importBatch): string {
                            $admNorm = strtolower(trim((string) $row['admission_number']));
                            $alreadyExists = Student::query()
                                ->whereRaw('LOWER(TRIM(admission_number)) = ?', [$admNorm])
                                ->exists();

                            if ($alreadyExists) {
                                return 'skipped';
                            }

                            $user = $this->identityCreator->create(
                                name: (string) $row['name'],
                                email: $row['email'] !== null ? (string) $row['email'] : null,
                                admissionNumber: (string) $row['admission_number'],
                                registrationNumber: (string) $row['registration_number'],
                                sbteNumber: $row['sbte_number'] !== null ? (string) $row['sbte_number'] : null,
                                status: (string) $row['status'],
                                statusReason: $row['status_reason'] !== null ? (string) $row['status_reason'] : null,
                            );

                            /** @var Student $student */
                            $student = Student::query()->create([
                                'user_id' => $user->id,
                                'home_department_id' => (string) $row['department_id'],
                                'admission_number' => (string) $row['admission_number'],
                                'registration_number' => (string) $row['registration_number'],
                                'sbte_number' => $row['sbte_number'] !== null ? (string) $row['sbte_number'] : null,
                                'admission_year' => (int) $row['admission_year'],
                                'admission_type' => (string) $row['admission_type'],
                                'quota' => $row['quota'] !== null ? (string) $row['quota'] : null,
                                'phone' => $row['phone'] !== null ? (string) $row['phone'] : null,
                                'date_of_joining' => $row['date_of_joining'],
                                'date_of_birth' => $row['date_of_birth'],
                                'guardian_name' => $row['guardian_name'],
                                'guardian_relationship' => $row['guardian_relationship'],
                                'guardian_mobile' => $row['guardian_mobile'],
                                'etl_run_id' => $run->id,
                            ]);

                            BatchEnrollment::query()->create([
                                'student_id' => $student->id,
                                'batch_id' => (string) $row['batch_id'],
                                'roll_number' => $row['roll_number'],
                                'is_active' => true,
                                'enrolled_at' => Carbon::now(),
                            ]);

                            $nextRowNumber = ((int) StudentImportRow::query()
                                ->where('batch_id', $importBatch->id)
                                ->max('row_number')) + 1;

                            StudentImportRow::query()->create([
                                'batch_id' => $importBatch->id,
                                'row_number' => $nextRowNumber,
                                'status' => 'created',
                                'payload' => [
                                    'name' => (string) $row['name'],
                                    'admission_number' => (string) $row['admission_number'],
                                    'registration_number' => (string) $row['registration_number'],
                                ],
                                'created_user_id' => $user->id,
                                'created_student_id' => $student->id,
                            ]);

                            return 'created';
                        }, static function (Throwable $e) use (&$errorReason): string {
                            $errorReason = 'commit_row_failed';

                            return 'failed:'.$e->getCode();
                        });

                        if ($outcome === 'created') {
                            $createdCount++;
                            $branch = (string) $row['department_code'];
                            $batchId = (string) $row['batch_id'];
                            $createdByBranch[$branch] = ($createdByBranch[$branch] ?? 0) + 1;
                            $createdByBatch[$batchId] = ($createdByBatch[$batchId] ?? 0) + 1;
                            $createdByClassroom[$classroomId] = ($createdByClassroom[$classroomId] ?? 0) + 1;
                        } elseif ($outcome === 'skipped') {
                            $skippedExistingCount++;
                        } else {
                            $failedRows[] = [
                                'admission_number' => $admNo,
                                'reason_code' => $errorReason ?? 'commit_row_failed',
                            ];
                        }
                    }
                });
            }

            // Refresh aggregate counters on per-class import batches.
            $importBatchesSummary = [];
            foreach ($importBatchByClassroom as $classroomId => $importBatch) {
                $totalLinked = StudentImportRow::query()
                    ->where('batch_id', $importBatch->id)
                    ->where('status', 'created')
                    ->count();

                $importBatch->forceFill([
                    'total_rows' => $totalLinked,
                    'valid_rows' => $totalLinked,
                    'created_count' => $totalLinked,
                    'completed_at' => Carbon::now(),
                ])->save();

                $importBatchesSummary[] = [
                    'classroom_id' => $classroomId,
                    'batch_id' => $importBatch->batch_id,
                    'student_import_batch_id' => $importBatch->id,
                    'total_created_rows' => $totalLinked,
                ];
            }

            ksort($createdByBranch);
            ksort($createdByBatch);
            ksort($createdByClassroom);

            $report = [
                'mode' => 'commit',
                'etl_run_id' => $run->id,
                'tagged_run' => [
                    'id' => $run->id,
                    'source_tag' => $run->source_tag,
                    'status' => ($failedRows !== [] && $createdCount === 0) ? 'failed' : 'completed',
                ],
                'summary' => [
                    'total_source_rows' => $drySummary['total_source_rows'],
                    'created' => $createdCount,
                    'skipped_existing' => $skippedExistingCount,
                    'quarantined' => $drySummary['quarantined'],
                    'failed' => count($failedRows),
                    'warnings_count' => $drySummary['warnings_count'],
                    'cleared_fields_count' => $drySummary['cleared_fields_count'],
                ],
                'created_by_branch' => $createdByBranch,
                'created_by_batch' => $createdByBatch,
                'created_by_classroom' => $createdByClassroom,
                'by_status' => $dryReport['by_status'],
                'by_admission_type' => $dryReport['by_admission_type'],
                'identifiers' => $dryReport['identifiers'],
                'warnings_summary' => $dryReport['warnings_summary'],
                'semester_drift_rows' => $dryReport['semester_drift_rows'],
                'quarantined_rows' => $dryReport['quarantined_rows'],
                'cleared_field_rows' => $dryReport['cleared_field_rows'],
                'failed_rows' => $failedRows,
                'import_batches' => $importBatchesSummary,
            ];

            $run->forceFill([
                'status' => ($failedRows !== [] && $createdCount === 0) ? 'failed' : 'completed',
                'created_count' => $createdCount,
                'skipped_existing_count' => $skippedExistingCount,
                'failed_count' => count($failedRows),
                'summary' => [
                    'created_by_branch' => $createdByBranch,
                    'created_by_batch' => $createdByBatch,
                    'created_by_classroom' => $createdByClassroom,
                ],
                'completed_at' => Carbon::now(),
            ])->save();

            return [
                'ok' => true,
                'preflight' => $plan['preflight'],
                'report' => $report,
            ];
        } catch (Throwable $e) {
            $run->forceFill([
                'status' => 'failed',
                'created_count' => $createdCount,
                'skipped_existing_count' => $skippedExistingCount,
                'failed_count' => count($failedRows),
                'completed_at' => Carbon::now(),
            ])->save();

            throw $e;
        } finally {
            $this->auditContext->forget();
        }
    }

    private function findOrCreateClassroomImportBatch(string $classroomId, string $batchId): StudentImportBatch
    {
        /** @var StudentImportBatch|null $existing */
        $existing = StudentImportBatch::query()
            ->where('source', 'legacy_etl')
            ->where('source_key', $classroomId)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        /** @var StudentImportBatch $created */
        $created = StudentImportBatch::query()->create([
            'uploaded_by_user_id' => null,
            'batch_id' => $batchId,
            'source' => 'legacy_etl',
            'source_key' => $classroomId,
            'filename' => "legacy_etl_{$classroomId}.sql",
            'file_hash' => hash('sha256', "legacy_etl:{$classroomId}"),
            'status' => 'completed',
            'started_at' => Carbon::now(),
            'completed_at' => Carbon::now(),
        ]);

        return $created;
    }
}
