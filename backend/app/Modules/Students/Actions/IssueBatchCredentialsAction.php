<?php

declare(strict_types=1);

namespace App\Modules\Students\Actions;

use App\Core\Audit\Savepoint;
use App\Modules\Identity\Contracts\CreatesStudentUserContract;
use App\Modules\Students\Exceptions\StudentConflictException;
use App\Modules\Students\Models\Student;
use App\Modules\Students\Models\StudentImportBatch;
use App\Modules\Students\Models\StudentImportRow;
use App\Modules\Students\Services\StudentScopeAuthorizer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

final class IssueBatchCredentialsAction
{
    public function __construct(
        private readonly StudentScopeAuthorizer $authorizer,
        private readonly CreatesStudentUserContract $studentUserCreator,
    ) {}

    /**
     * @return array{
     *     import_batch_id: string,
     *     issued_count: int,
     *     skipped_already_logged_in: int,
     *     credentials: list<array{
     *         student_id: string,
     *         name: string,
     *         admission_number: string,
     *         registration_number: string,
     *         temporary_password: string,
     *         expires_at: string
     *     }>
     * }
     */
    public function execute(Authenticatable $actor, string $importBatchId): array
    {
        /** @var StudentImportBatch $batch */
        $batch = StudentImportBatch::query()->findOrFail($importBatchId);
        $this->authorizer->authorizeBatch($actor, $batch->batch_id, 'students.credentials.issue');

        if ($batch->status !== 'completed') {
            throw new StudentConflictException(
                "Import batch [{$batch->id}] is [{$batch->status}]; credentials can only be issued after commit completes.",
                'import-not-completed',
                409,
            );
        }

        $credentials = [];
        $skippedAlreadyLoggedIn = 0;

        StudentImportRow::query()
            ->where('batch_id', $batch->id)
            ->where('status', 'created')
            ->whereNotNull('created_student_id')
            ->orderBy('row_number')
            ->chunkById(50, function ($rows) use (&$credentials, &$skippedAlreadyLoggedIn): void {
                DB::connection('tenant')->transaction(function () use ($rows, &$credentials, &$skippedAlreadyLoggedIn): void {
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

                        $issued = Savepoint::attempt(
                            fn (): array => $this->studentUserCreator->issueTemporaryPassword($student->user_id)
                        );
                        if ($issued === null) {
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
            });

        DB::connection('tenant')->transaction(static function () use ($batch, $credentials, $skippedAlreadyLoggedIn): void {
            activity('students')
                ->event('student_credentials.batch_issued')
                ->performedOn($batch)
                ->withProperties([
                    'import_batch_id' => $batch->id,
                    'issued_count' => count($credentials),
                    'skipped_already_logged_in' => $skippedAlreadyLoggedIn,
                ])
                ->log('Issued temporary credentials for student import batch.');
        });

        return [
            'import_batch_id' => $batch->id,
            'issued_count' => count($credentials),
            'skipped_already_logged_in' => $skippedAlreadyLoggedIn,
            'credentials' => $credentials,
        ];
    }
}
