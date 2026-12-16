<?php

declare(strict_types=1);

namespace App\Modules\Students\Jobs;

use App\Core\Audit\Savepoint;
use App\Core\Audit\ScopedActivity;
use App\Core\Tenancy\Jobs\TenantJob;
use App\Modules\Identity\Contracts\CreatesStudentUserContract;
use App\Modules\Organisation\Contracts\BatchLookupContract;
use App\Modules\Students\Models\BatchEnrollment;
use App\Modules\Students\Models\Student;
use App\Modules\Students\Models\StudentImportBatch;
use App\Modules\Students\Models\StudentImportRow;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

final class CommitStudentImportJob extends TenantJob
{
    public function __construct(
        public readonly string $batchId,
        public readonly string $actorUserId,
    ) {}

    public function handle(
        CreatesStudentUserContract $studentUserCreator,
        BatchLookupContract $batchLookup,
    ): void {
        /** @var StudentImportBatch|null $batch */
        $batch = StudentImportBatch::query()->find($this->batchId);
        if ($batch === null || $batch->status === 'completed') {
            return;
        }

        $batchInfo = $batchLookup->findBatch($batch->batch_id);

        DB::connection('tenant')->transaction(static function () use ($batch): void {
            $batch->forceFill([
                'status' => 'processing',
                'started_at' => $batch->started_at ?? Carbon::now(),
            ])->save();
        });

        $createdCount = $batch->created_count;
        $skippedCount = $batch->skipped_duplicate_count;
        $failedCount = $batch->failed_count;
        /** @var list<array<string, mixed>> $errorSummary */
        $errorSummary = is_array($batch->error_summary) ? $batch->error_summary : [];

        StudentImportRow::query()
            ->where('batch_id', $batch->id)
            ->whereIn('status', ['invalid', 'duplicate'])
            ->orderBy('row_number')
            ->chunkById(50, function ($rows) use (&$errorSummary): void {
                foreach ($rows as $row) {
                    if (count($errorSummary) < 500) {
                        $errorSummary[] = [
                            'row_number' => $row->row_number,
                            'status' => $row->status,
                            'payload' => $row->payload,
                            'errors' => $row->errors ?? [],
                        ];
                    }
                }
            });

        StudentImportRow::query()
            ->where('batch_id', $batch->id)
            ->whereIn('status', ['valid', 'warning'])
            ->orderBy('row_number')
            ->chunkById(50, function ($rows) use (
                $batch,
                $batchInfo,
                $studentUserCreator,
                &$createdCount,
                &$skippedCount,
                &$failedCount,
                &$errorSummary
            ): void {
                foreach ($rows as $row) {
                    try {
                        $result = DB::connection('tenant')->transaction(function () use (
                            $row,
                            $batch,
                            $batchInfo,
                            $studentUserCreator
                        ): string {
                            $payload = $row->payload;
                            $admissionNumber = (string) $payload['admission_number'];
                            $registrationNumber = (string) $payload['registration_number'];
                            $sbteNumber = isset($payload['sbte_number']) && $payload['sbte_number'] !== ''
                                ? (string) $payload['sbte_number']
                                : null;
                            $email = isset($payload['email']) && $payload['email'] !== ''
                                ? (string) $payload['email']
                                : null;
                            $rollNumber = isset($payload['roll_number'])
                                ? (int) $payload['roll_number']
                                : null;

                            $handles = [
                                strtolower(trim($admissionNumber)),
                                strtolower(trim($registrationNumber)),
                            ];
                            if ($sbteNumber !== null) {
                                $handles[] = strtolower(trim($sbteNumber));
                            }
                            if ($email !== null) {
                                $handles[] = strtolower(trim($email));
                            }

                            $conflicts = $studentUserCreator->findExistingIdentifierValues($handles);
                            $rollConflict = $rollNumber !== null && BatchEnrollment::query()
                                ->where('batch_id', $batch->batch_id)
                                ->whereRaw('is_active is true')
                                ->where('roll_number', $rollNumber)
                                ->exists();

                            if ($conflicts !== [] || $rollConflict) {
                                $row->update([
                                    'status' => 'skipped',
                                    'errors' => ['Duplicate identifier or roll_number detected at commit time.'],
                                ]);

                                return 'skipped';
                            }

                            $createdUser = Savepoint::attempt(function () use (
                                $studentUserCreator,
                                $payload,
                                $email,
                                $admissionNumber,
                                $registrationNumber,
                                $sbteNumber
                            ) {
                                return $studentUserCreator->create(
                                    name: (string) $payload['name'],
                                    email: $email,
                                    admissionNumber: $admissionNumber,
                                    registrationNumber: $registrationNumber,
                                    sbteNumber: $sbteNumber,
                                );
                            });

                            if ($createdUser === null) {
                                $row->update([
                                    'status' => 'failed',
                                    'errors' => ['Failed to create user account due to database constraint.'],
                                ]);

                                return 'failed';
                            }

                            /** @var Student $student */
                            $student = Student::query()->create([
                                'user_id' => $createdUser->id,
                                'home_department_id' => (string) $payload['home_department_id'],
                                'admission_number' => $admissionNumber,
                                'registration_number' => $registrationNumber,
                                'sbte_number' => $sbteNumber,
                                'admission_year' => (int) $payload['admission_year'],
                                'admission_type' => (string) $payload['admission_type'],
                                'quota' => $payload['quota'] ?? null,
                                'phone' => $payload['phone'] ?? null,
                                'date_of_joining' => $payload['date_of_joining'] ?? null,
                                'date_of_birth' => $payload['date_of_birth'] ?? null,
                                'gender' => $payload['gender'] ?? null,
                                'guardian_name' => $payload['guardian_name'] ?? null,
                                'guardian_relationship' => $payload['guardian_relationship'] ?? null,
                                'guardian_mobile' => $payload['guardian_mobile'] ?? null,
                            ]);

                            BatchEnrollment::query()->create([
                                'student_id' => $student->id,
                                'batch_id' => $batch->batch_id,
                                'roll_number' => $rollNumber,
                                'is_active' => true,
                                'enrolled_at' => Carbon::now(),
                            ]);

                            $row->update([
                                'status' => 'created',
                                'created_user_id' => $createdUser->id,
                                'created_student_id' => $student->id,
                            ]);

                            ScopedActivity::log(
                                'students',
                                departmentScopeLabel: $batchInfo['managing_department_scope_label'] ?? null,
                                batchScopeLabel: $batchInfo['scope_label'] ?? null,
                                subjectUserId: $createdUser->id,
                            )
                                ->event('student.created')
                                ->performedOn($student)
                                ->withProperties([
                                    'import_batch_id' => $batch->id,
                                    'target_batch_id' => $batch->batch_id,
                                    'admission_number' => $admissionNumber,
                                    'registration_number' => $registrationNumber,
                                ])
                                ->log("Imported student [{$student->registration_number}].");

                            return 'created';
                        });

                        if ($result === 'created') {
                            $createdCount++;
                        } elseif ($result === 'skipped') {
                            $skippedCount++;
                        } else {
                            $failedCount++;
                        }
                    } catch (Throwable $e) {
                        $failedCount++;
                        if (count($errorSummary) < 500) {
                            $errorSummary[] = [
                                'row_number' => $row->row_number,
                                'status' => 'failed',
                                'errors' => [$e->getMessage()],
                            ];
                        }
                        Savepoint::attempt(static function () use ($row, $e): void {
                            $row->update([
                                'status' => 'failed',
                                'errors' => [$e->getMessage()],
                            ]);
                        });
                    }
                }
            });

        DB::connection('tenant')->transaction(static function () use (
            $batch,
            $createdCount,
            $skippedCount,
            $failedCount,
            $errorSummary
        ): void {
            $batch->forceFill([
                'status' => 'completed',
                'created_count' => $createdCount,
                'skipped_duplicate_count' => $skippedCount,
                'failed_count' => $failedCount,
                'error_summary' => $errorSummary,
                'completed_at' => Carbon::now(),
            ])->save();
        });
    }
}
