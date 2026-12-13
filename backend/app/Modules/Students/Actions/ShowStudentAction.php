<?php

declare(strict_types=1);

namespace App\Modules\Students\Actions;

use App\Modules\Students\Exceptions\StudentConflictException;
use App\Modules\Students\Models\Student;
use App\Modules\Students\Services\StudentScopeAuthorizer;
use Illuminate\Contracts\Auth\Authenticatable;

final class ShowStudentAction
{
    public function __construct(
        private readonly StudentScopeAuthorizer $authorizer,
    ) {}

    public function execute(Authenticatable $actor, Student $student): Student
    {
        $enrollment = $student->activeEnrollment;
        if ($enrollment === null) {
            throw new StudentConflictException('Student has no active batch enrollment.', 'no-active-enrollment', 422);
        }

        $this->authorizer->authorizeBatch($actor, $enrollment->batch_id, 'students.student.view');

        return $student->load('activeEnrollment');
    }
}
