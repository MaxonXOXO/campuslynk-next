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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class CreateStudentAction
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
    public function execute(Authenticatable $actor, array $data): array
    {
        $batchId = (string) $data['batch_id'];
        $batch = $this->authorizer->authorizeBatch($actor, $batchId, 'students.student.create');

        $admissionNumber = trim((string) $data['admission_number']);
        $admissionType = strtolower(trim((string) ($data['admission_type'] ?? 'regular')));
        $admissionYear = isset($data['admission_year']) && $data['admission_year'] !== ''
            ? (int) $data['admission_year']
            : ($batch['start_year'] + ($admissionType === 'let' ? 1 : 0));

        $registrationNumber = isset($data['registration_number']) && trim((string) $data['registration_number']) !== ''
            ? strtoupper(trim((string) $data['registration_number']))
            : $this->formatter->deriveRegistrationNumber(
                batchStartYear: $batch['start_year'],
                departmentCode: $batch['department_code'],
                admissionNumber: $admissionNumber,
                admissionType: $admissionType,
            );

        $sbteNumber = isset($data['sbte_number']) && trim((string) $data['sbte_number']) !== ''
            ? strtoupper(trim((string) $data['sbte_number']))
            : null;
        $email = isset($data['email']) && trim((string) $data['email']) !== ''
            ? strtolower(trim((string) $data['email']))
            : null;
        $rollNumber = isset($data['roll_number']) && $data['roll_number'] !== ''
            ? (int) $data['roll_number']
            : null;

        $warnings = [];
        $phoneNorm = $this->formatter->normalisePhone(
            isset($data['phone']) ? (string) $data['phone'] : null,
            'phone',
        );
        if ($phoneNorm['warning'] !== null) {
            $warnings[] = $phoneNorm['warning'];
        }

        $guardNorm = $this->formatter->normalisePhone(
            isset($data['guardian_mobile']) ? (string) $data['guardian_mobile'] : null,
            'guardian_mobile',
        );
        if ($guardNorm['warning'] !== null) {
            $warnings[] = $guardNorm['warning'];
        }

        $handles = [
            strtolower($admissionNumber),
            strtolower($registrationNumber),
        ];
        if ($sbteNumber !== null) {
            $handles[] = strtolower($sbteNumber);
        }
        if ($email !== null) {
            $handles[] = $email;
        }

        $existing = $this->studentUserCreator->findExistingIdentifierValues($handles);
        if ($existing !== []) {
            throw new StudentConflictException(
                'Duplicate student identifier(s): '.implode(', ', $existing).'.',
                'duplicate-student-identifier',
                409,
            );
        }

        if ($rollNumber !== null && BatchEnrollment::query()
            ->where('batch_id', $batchId)
            ->whereRaw('is_active is true')
            ->where('roll_number', $rollNumber)
            ->exists()) {
            throw new StudentConflictException(
                "Roll number [{$rollNumber}] is already assigned in this batch.",
                'duplicate-roll-number',
                409,
            );
        }

        /** @var Student $student */
        $student = DB::connection('tenant')->transaction(function () use (
            $data,
            $batch,
            $batchId,
            $admissionNumber,
            $registrationNumber,
            $sbteNumber,
            $email,
            $rollNumber,
            $admissionYear,
            $admissionType,
            $phoneNorm,
            $guardNorm
        ): Student {
            $user = $this->studentUserCreator->create(
                name: trim((string) $data['name']),
                email: $email,
                admissionNumber: $admissionNumber,
                registrationNumber: $registrationNumber,
                sbteNumber: $sbteNumber,
            );

            /** @var Student $created */
            $created = Student::query()->create([
                'user_id' => $user->id,
                'home_department_id' => $batch['department_id'],
                'admission_number' => $admissionNumber,
                'registration_number' => $registrationNumber,
                'sbte_number' => $sbteNumber,
                'admission_year' => $admissionYear,
                'admission_type' => $admissionType,
                'quota' => isset($data['quota']) && trim((string) $data['quota']) !== '' ? strtoupper(trim((string) $data['quota'])) : null,
                'phone' => $phoneNorm['value'],
                'date_of_joining' => $data['date_of_joining'] ?? null,
                'date_of_birth' => $data['date_of_birth'] ?? null,
                'gender' => isset($data['gender']) && trim((string) $data['gender']) !== '' ? trim((string) $data['gender']) : null,
                'guardian_name' => isset($data['guardian_name']) && trim((string) $data['guardian_name']) !== '' ? trim((string) $data['guardian_name']) : null,
                'guardian_relationship' => isset($data['guardian_relationship']) && trim((string) $data['guardian_relationship']) !== '' ? trim((string) $data['guardian_relationship']) : null,
                'guardian_mobile' => $guardNorm['value'],
            ]);

            BatchEnrollment::query()->create([
                'student_id' => $created->id,
                'batch_id' => $batchId,
                'roll_number' => $rollNumber,
                'is_active' => true,
                'enrolled_at' => Carbon::now(),
            ]);

            ScopedActivity::log(
                'students',
                departmentScopeLabel: $batch['managing_department_scope_label'],
                batchScopeLabel: $batch['scope_label'],
                subjectUserId: $user->id,
            )
                ->event('student.created')
                ->performedOn($created)
                ->withProperties([
                    'batch_id' => $batchId,
                    'admission_number' => $admissionNumber,
                    'registration_number' => $registrationNumber,
                ])
                ->log("Created student [{$created->registration_number}].");

            return $created->load('activeEnrollment');
        });

        return [
            'student' => $student,
            'warnings' => $warnings,
        ];
    }
}
