<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Core\Tenancy\Models\TenantSetting;
use App\Modules\Identity\Exceptions\UnauthorizedDelegationException;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use InvalidArgumentException;

final class StaffPoolScopeResolver
{
    public const string SCOPE_DEPARTMENT = 'department';

    public const string SCOPE_INSTITUTION = 'institution';

    /** @var list<string> */
    private const STAFF_APPOINTMENT_ROLES = [
        'lecturer',
        'demonstrator',
        'workshop_instructor',
        'trade_instructor',
        'tradesman',
        'laboratory_assistant',
        'physical_instructor',
        'tutor',
        'mentor',
        'course_teacher',
    ];

    public function __construct(
        private readonly ScopeAuthorizer $authorizer,
    ) {}

    public function currentPoolScope(): string
    {
        /** @var TenantSetting|null $setting */
        $setting = TenantSetting::query()
            ->where('key', 'appointments.staff_pool_scope')
            ->first();

        $val = ($setting !== null && is_array($setting->value))
            ? ($setting->value['scope'] ?? null)
            : null;

        return $val === self::SCOPE_INSTITUTION
            ? self::SCOPE_INSTITUTION
            : self::SCOPE_DEPARTMENT;
    }

    public function enforceTargetPool(User $assigner, User $targetUser, string $roleKey): void
    {
        if (! in_array($roleKey, self::STAFF_APPOINTMENT_ROLES, true)) {
            return;
        }

        if ($targetUser->type !== 'staff' || ! $targetUser->isActive()) {
            throw new InvalidArgumentException("Target user [{$targetUser->id}] must be an active staff account for role [{$roleKey}].");
        }

        if ($this->currentPoolScope() === self::SCOPE_INSTITUTION) {
            return;
        }

        if ($this->authorizer->canAccessUser($assigner, 'identity.role.assign', $targetUser)) {
            return;
        }

        // Completely unassigned active staff (no active role assignments and no requested_department_id)
        // can be appointed into the assigner's department; staff linked to another department are rejected.
        $hasAnyActiveAssignment = RoleAssignment::query()
            ->active()
            ->where('user_id', $targetUser->id)
            ->exists();
        $hasRequestedDept = is_string($targetUser->staffProfile?->requested_department_id)
            && $targetUser->staffProfile->requested_department_id !== '';

        if (! $hasAnyActiveAssignment && ! $hasRequestedDept) {
            return;
        }

        throw new UnauthorizedDelegationException(
            "Target staff member [{$targetUser->id}] is outside your department scope under the current appointments.staff_pool_scope setting."
        );
    }
}
