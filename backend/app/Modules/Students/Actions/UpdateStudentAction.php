<?php

declare(strict_types=1);

namespace App\Modules\Students\Actions;

use App\Core\Audit\ScopedActivity;
use App\Modules\Identity\Contracts\CreatesStudentUserContract;
use App\Modules\Students\Exceptions\StudentConflictException;
use App\Modules\Students\Models\BatchEnrollment;
use App\Modules\Students\Models\Student;
use App\Modules\Students\Services\StudentIdentifierFormatter;
use App\Modules\Students\Services\StudentScopeAuthorizer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

final class UpdateStudentAction
{
    public function __construct(
        private readonly StudentScopeAuthorizer $authorizer,
        private readonly StudentIdentifierFormatter $formatter,
        private readonly CreatesStudentUserContract $studentUserCreator,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{student: Student, warnings: list<string>}
     */
    public function execute(Authenticatable $actor, Student $student, array $data): array
    {
        $enrollment = $student->activeEnrollment;
        if ($enrollment === null) {
            throw new StudentConflictException('Student has no active batch enrollment.', 'no-active-enrollment', 422);
        }

        $batch = $this->authorizer->authorizeBatch($actor, $enrollment->batch_id, 'students.student.update');

        $warnings = [];

        $admissionNumber = array_key_exists('admission_number', $data)
            ? trim((string) $data['admission_number'])
            : $student->admission_number;
        $registrationNumber = array_key_exists('registration_number', $data)
            ? strtoupper(trim((string) $data['registration_number']))
            : $student->registration_number;
        $sbteNumber = array_key_exists('sbte_number', $data)
            ? (trim((string) $data['sbte_number']) !== '' ? strtoupper(trim((string) $data['sbte_number'])) : null)
            : $student->sbte_number;
        $email = array_key_exists('email', $data)
            ? (trim((string) $data['email']) !== '' ? strtolower(trim((string) $data['email'])) : null)
            : null;

        $phone = $student->phone;
        if (array_key_exists('phone', $data)) {
            $phoneNorm = $this->formatter->normalisePhone(
                $data['phone'] !== null ? (string) $data['phone'] : null,
                'phone',
            );
            $phone = $phoneNorm['value'];
            if ($phoneNorm['warning'] !== null) {
                $warnings[] = $phoneNorm['warning'];
            }
        }

        $guardianMobile = $student->guardian_mobile;
        if (array_key_exists('guardian_mobile', $data)) {
            $guardNorm = $this->formatter->normalisePhone(
                $data['guardian_mobile'] !== null ? (string) $data['guardian_mobile'] : null,
                'guardian_mobile',
            );
            $guardianMobile = $guardNorm['value'];
            if ($guardNorm['warning'] !== null) {
                $warnings[] = $guardNorm['warning'];
            }
        }

        if (array_key_exists('roll_number', $data) && $data['roll_number'] !== null) {
            $rollNumber = (int) $data['roll_number'];
            $rollConflict = BatchEnrollment::query()
                ->where('batch_id', $enrollment->batch_id)
                ->whereRaw('is_active is true')
                ->where('roll_number', $rollNumber)
                ->where('student_id', '!=', $student->id)
                ->exists();
            if ($rollConflict) {
                throw new StudentConflictException(
                    "Roll number [{$rollNumber}] is already assigned in this batch.",
                    'duplicate-roll-number',
                    409,
                );
            }
        }

        /** @var Student $updated */
        $updated = DB::connection('tenant')->transaction(function () use (
            $student,
            $enrollment,
            $data,
            $admissionNumber,
            $registrationNumber,
            $sbteNumber,
            $email,
            $batch,
            $phone,
            $guardianMobile
        ): Student {
            $student->forceFill([
                'admission_number' => $admissionNumber,
                'registration_number' => $registrationNumber,
                'sbte_number' => $sbteNumber,
                'quota' => array_key_exists('quota', $data) ? $data['quota'] : $student->quota,
                'phone' => $phone,
                'date_of_joining' => array_key_exists('date_of_joining', $data) ? $data['date_of_joining'] : $student->date_of_joining,
                'date_of_birth' => array_key_exists('date_of_birth', $data) ? $data['date_of_birth'] : $student->date_of_birth,
                'gender' => array_key_exists('gender', $data) ? $data['gender'] : $student->gender,
                'guardian_name' => array_key_exists('guardian_name', $data) ? $data['guardian_name'] : $student->guardian_name,
                'guardian_relationship' => array_key_exists('guardian_relationship', $data) ? $data['guardian_relationship'] : $student->guardian_relationship,
                'guardian_mobile' => $guardianMobile,
            ])->save();

            if (array_key_exists('roll_number', $data)) {
                $enrollment->forceFill([
                    'roll_number' => $data['roll_number'] !== null ? (int) $data['roll_number'] : null,
                ])->save();
            }

            $this->studentUserCreator->syncIdentifiers(
                userId: $student->user_id,
                email: $email,
                admissionNumber: $admissionNumber,
                registrationNumber: $registrationNumber,
                sbteNumber: $sbteNumber,
            );

            ScopedActivity::log(
                'students',
                departmentScopeLabel: $batch['managing_department_scope_label'],
                batchScopeLabel: $batch['scope_label'],
                subjectUserId: $student->user_id,
            )
                ->event('student.updated')
                ->performedOn($student)
                ->log("Updated student [{$student->registration_number}].");

            return $student->refresh()->load('activeEnrollment');
        });

        return [
            'student' => $updated,
            'warnings' => $warnings,
        ];
    }
}
