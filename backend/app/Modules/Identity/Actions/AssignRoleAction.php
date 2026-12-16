<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Core\Audit\ScopedActivity;
use App\Modules\Identity\Events\RoleAssigned;
use App\Modules\Identity\Exceptions\SingletonRoleConflictException;
use App\Modules\Identity\Exceptions\UnauthorizedDelegationException;
use App\Modules\Identity\Models\DelegationRule;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\IdentityAuditScope;
use App\Modules\Identity\Services\ScopeAuthorizer;
use App\Modules\Identity\Services\StaffPoolScopeResolver;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

final class AssignRoleAction
{
    public function __construct(
        protected ScopeAuthorizer $authorizer,
        protected StaffPoolScopeResolver $staffPool,
    ) {}

    public function execute(
        User $assigner,
        User $targetUser,
        Role $targetRole,
        string $scopeType,
        string $scopeLabel,
        ?string $scopeId = null,
        ?Carbon $validFrom = null,
        ?Carbon $validTo = null,
        ?string $orderRecord = null,
        bool $bypassDelegationCheck = false
    ): RoleAssignment {
        // Validate scope label pattern strictly per ADR-0013
        if (! preg_match('/^[a-zA-Z0-9_]{1,63}$/', $scopeLabel)) {
            throw new InvalidArgumentException("Malformed scope label [{$scopeLabel}]. Scope labels must match /^[a-zA-Z0-9_]{1,63}$/.");
        }

        if (! in_array($scopeType, $targetRole->allowedScopeTypes(), true)) {
            throw new InvalidArgumentException("Scope type [{$scopeType}] is not allowed for role [{$targetRole->key}].");
        }

        if (! $targetRole->is_active) {
            throw new InvalidArgumentException("Role [{$targetRole->key}] is disabled.");
        }

        // 1. Delegation matrix verification & staff-pool enforcement (unless bypassed during system bootstrap)
        if (! $bypassDelegationCheck) {
            $this->verifyDelegation($assigner, $targetRole, $scopeType, $scopeLabel, $scopeId, $orderRecord);
            $this->staffPool->enforceTargetPool($assigner, $targetUser, $targetRole->key);
        }

        // 2. Insert assignment with singleton exclusion constraint safety
        try {
            /** @var RoleAssignment $assignment */
            $assignment = RoleAssignment::create([
                'user_id' => $targetUser->id,
                'role_id' => $targetRole->id,
                'scope_type' => $scopeType,
                'scope_id' => $scopeId,
                'scope_label' => $scopeLabel,
                'is_singleton' => $targetRole->is_singleton,
                'valid_from' => $validFrom ?? Carbon::now(),
                'valid_to' => $validTo,
                'is_active' => true,
                'assigned_by_user_id' => $assigner->id,
                'order_record' => $orderRecord,
            ]);
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'role_assignments_singleton_no_overlap')) {
                throw new SingletonRoleConflictException(
                    "Role [{$targetRole->name}] is a singleton and is already actively assigned for scope [{$scopeLabel}]."
                );
            }
            throw $e;
        }

        // 3. Activity audit logging (spatie/laravel-activitylog)
        [$deptScopeLabel, $batchScopeLabel] = IdentityAuditScope::forRoleAssignment($assignment);
        ScopedActivity::log(
            'rbac',
            departmentScopeLabel: $deptScopeLabel,
            batchScopeLabel: $batchScopeLabel,
            subjectUserId: $targetUser->id,
        )
            ->event('role_assignment.created')
            ->performedOn($assignment)
            ->causedBy($assigner)
            ->withProperties([
                'target_user_id' => $targetUser->id,
                'role_key' => $targetRole->key,
                'scope_label' => $scopeLabel,
                'order_record' => $orderRecord,
            ])
            ->log("Assigned role [{$targetRole->key}] to user [{$targetUser->name}] at scope [{$scopeLabel}].");

        // 4. Dispatch domain event
        RoleAssigned::dispatch($assignment);

        return $assignment;
    }

    /**
     * Verify delegation rules and scope authority.
     */
    protected function verifyDelegation(
        User $assigner,
        Role $targetRole,
        string $scopeType,
        string $scopeLabel,
        ?string $scopeId,
        ?string $orderRecord
    ): void {
        $assignments = $this->authorizer->activeAssignmentsForPermission($assigner, 'identity.role.assign');
        $rules = DelegationRule::where('assignee_role_key', $targetRole->key)->get()->keyBy('assigner_role_key');
        $missingOrder = false;

        foreach ($assignments as $grantor) {
            $rule = $rules->get($grantor->role->key);
            if ($rule === null) {
                continue;
            }

            if (! $this->authorizer->canAtScopeForAssignment(
                $assigner, 'identity.role.assign', $grantor, $scopeLabel, $scopeType, $scopeId
            )) {
                continue;
            }

            if ($rule->requires_order_record && ($orderRecord === null || trim($orderRecord) === '')) {
                $missingOrder = true;

                continue;
            }

            return;
        }

        if ($missingOrder) {
            throw new InvalidArgumentException("Assigning role [{$targetRole->key}] requires an official order reference.");
        }

        throw new UnauthorizedDelegationException(
            "No single active assignment permits assigning role [{$targetRole->key}] at scope [{$scopeLabel}]."
        );
    }
}
