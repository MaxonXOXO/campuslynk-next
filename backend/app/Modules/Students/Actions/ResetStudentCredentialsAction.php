<?php

declare(strict_types=1);

namespace App\Modules\Students\Actions;

use App\Core\Audit\ScopedActivity;
use App\Modules\Identity\Contracts\CreatesStudentUserContract;
use App\Modules\Students\Exceptions\StudentConflictException;
use App\Modules\Students\Models\Student;
use App\Modules\Students\Services\StudentScopeAuthorizer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

final class ResetStudentCredentialsAction
{
    public function __construct(
        private readonly StudentScopeAuthorizer $authorizer,
        private readonly CreatesStudentUserContract $studentUserCreator,
    ) {}

    /**
     * @return array{
     *     student_id: string,
     *     admission_number: string,
     *     registration_number: string,
     *     temporary_password: string,
     *     expires_at: string
     * }
     */
    public function execute(Authenticatable $actor, Student $student): array
    {
        $enrollment = $student->activeEnrollment;
        if ($enrollment === null) {
            throw new StudentConflictException('Student has no active batch enrollment.', 'no-active-enrollment', 422);
        }

        $batch = $this->authorizer->authorizeBatch($actor, $enrollment->batch_id, 'students.credentials.issue');

        if (! $this->studentUserCreator->isEligibleForCredentialIssue($student->user_id)) {
            throw new StudentConflictException(
                'Student has already logged in; temporary credential reset is only permitted before first login.',
                'student-already-logged-in',
                409,
            );
        }

        return DB::connection('tenant')->transaction(function () use ($student, $batch): array {
            $issued = $this->studentUserCreator->issueTemporaryPassword($student->user_id);

            ScopedActivity::log(
                'students',
                departmentScopeLabel: $batch['managing_department_scope_label'],
                batchScopeLabel: $batch['scope_label'],
                subjectUserId: $student->user_id,
            )
                ->event('student_credentials.reset')
                ->performedOn($student)
                ->withProperties([
                    'student_id' => $student->id,
                    'registration_number' => $student->registration_number,
                ])
                ->log("Reset temporary credentials for student [{$student->registration_number}].");

            return [
                'student_id' => $student->id,
                'admission_number' => $student->admission_number,
                'registration_number' => $student->registration_number,
                'temporary_password' => $issued['temporary_password'],
                'expires_at' => $issued['expires_at'],
            ];
        });
    }
}
