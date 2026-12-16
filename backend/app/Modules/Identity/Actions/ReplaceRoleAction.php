<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Core\Audit\ScopedActivity;
use App\Modules\Identity\Events\RoleAssigned;
use App\Modules\Identity\Events\RoleRevoked;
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
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class ReplaceRoleAction
{
    public function __construct(
        private readonly ScopeAuthorizer $authorizer,
        private readonly StaffPoolScopeResolver $staffPool,
    ) {}

    /**
     * Atomically end the active singleton role assignment at the given scope and start
     * the replacement assignment in a single transaction.
     *
     * @return array{assignment: RoleAssignment, previous_assignment_id: string}
     */
    public function execute(
        User $assigner,
        User $targetUser,
        Role $targetRole,
        string $scopeType,
        string $scopeLabel,
        string $reason,
        ?string $scopeId = null,
        ?string $orderRecord = null,
    ): array {
        if (! preg_match('/^[a-zA-Z0-9_]{1,63}$/', $scopeLabel)) {
            throw new InvalidArgumentException("Malformed scope label [{$scopeLabel}]. Scope labels must match /^[a-zA-Z0-9_]{1,63}$/.");
        }

        if (! $targetRole->is_singleton) {
            throw new InvalidArgumentException("Role [{$targetRole->key}] is not a singleton role.");
        }

        if (! in_array($scopeType, $targetRole->allowedScopeTypes(), true)) {
            throw new InvalidArgumentException("Scope type [{$scopeType}] is not allowed for role [{$targetRole->key}].");
        }

        if (! $targetRole->is_active) {
            throw new InvalidArgumentException("Role [{$targetRole->key}] is disabled.");
        }

        $trimmedReason = trim($reason);
        if (mb_strlen($trimmedReason) < 5 || mb_strlen($trimmedReason) > 500) {
            throw new InvalidArgumentException('Replacement reason must be between 5 and 500 characters.');
        }

        $this->verifyDelegation($assigner, $targetRole, $scopeType, $scopeLabel, $scopeId, $orderRecord);
        $this->staffPool->enforceTargetPool($assigner, $targetUser, $targetRole->key);

        return DB::connection('tenant')->transaction(function () use (
            $assigner,
            $targetUser,
            $targetRole,
            $scopeType,
            $scopeLabel,
            $scopeId,
            $trimmedReason,
            $orderRecord,
        ): array {
            DB::connection('tenant')->statement(
                'SELECT pg_advisory_xact_lock(hashtext(?))',
                ["role:{$targetRole->key}:{$scopeLabel}"]
            );

            /** @var RoleAssignment|null $outgoing */
            $outgoing = RoleAssignment::query()
                ->where('role_id', $targetRole->id)
                ->where('scope_label', $scopeLabel)
                ->whereRaw('is_active is true')
                ->lockForUpdate()
                ->first();

            if ($outgoing === null) {
                throw new SingletonRoleConflictException(
                    "No active [{$targetRole->name}] assignment exists at scope [{$scopeLabel}] to replace.",
                    'no-active-assignment'
                );
            }

            if ($outgoing->user_id === $targetUser->id) {
                throw new SingletonRoleConflictException(
                    "User [{$targetUser->name}] already holds [{$targetRole->name}] at scope [{$scopeLabel}].",
                    'same-holder'
                );
            }

            $now = Carbon::now();
            $effectiveAt = ($outgoing->valid_from !== null && $outgoing->valid_from->gte($now))
                ? $outgoing->valid_from->copy()->addMicrosecond()
                : $now;

            $outgoing->is_active = false;
            $outgoing->valid_to = $effectiveAt;
            $outgoing->reason = $trimmedReason;
            $outgoing->save();

            try {
                /** @var RoleAssignment $incoming */
                $incoming = RoleAssignment::create([
                    'user_id' => $targetUser->id,
                    'role_id' => $targetRole->id,
                    'scope_type' => $scopeType,
                    'scope_id' => $scopeId ?? $outgoing->scope_id,
                    'scope_label' => $scopeLabel,
                    'is_singleton' => true,
                    'valid_from' => $effectiveAt,
                    'valid_to' => null,
                    'is_active' => true,
                    'assigned_by_user_id' => $assigner->id,
                    'order_record' => $orderRecord,
                    'reason' => $trimmedReason,
                ]);
            } catch (QueryException $e) {
                if (str_contains($e->getMessage(), 'role_assignments_singleton_no_overlap')) {
                    throw new SingletonRoleConflictException(
                        "Role [{$targetRole->name}] is a singleton and is already actively assigned for scope [{$scopeLabel}].",
                        'singleton-role-conflict'
                    );
                }
                throw $e;
            }

            [$deptScopeLabel, $batchScopeLabel] = IdentityAuditScope::forRoleAssignment($incoming);
            ScopedActivity::log(
                'rbac',
                departmentScopeLabel: $deptScopeLabel,
                batchScopeLabel: $batchScopeLabel,
                subjectUserId: $targetUser->id,
            )
                ->event('role_assignment.replaced')
                ->performedOn($incoming)
                ->causedBy($assigner)
                ->withProperties([
                    'previous_assignment_id' => $outgoing->id,
                    'previous_user_id' => $outgoing->user_id,
                    'new_assignment_id' => $incoming->id,
                    'target_user_id' => $targetUser->id,
                    'role_key' => $targetRole->key,
                    'scope_label' => $scopeLabel,
                    'reason' => $trimmedReason,
                    'order_record' => $orderRecord,
                ])
                ->log("Replaced [{$targetRole->key}] at scope [{$scopeLabel}] with [{$targetUser->name}].");

            RoleRevoked::dispatch($outgoing);
            RoleAssigned::dispatch($incoming);

            return [
                'assignment' => $incoming,
                'previous_assignment_id' => $outgoing->id,
            ];
        });
    }

    private function verifyDelegation(
        User $assigner,
        Role $targetRole,
        string $scopeType,
        string $scopeLabel,
        ?string $scopeId,
        ?string $orderRecord,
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
            throw new InvalidArgumentException("Replacing role [{$targetRole->key}] requires an official order reference.");
        }

        throw new UnauthorizedDelegationException(
            "No single active assignment permits replacing role [{$targetRole->key}] at scope [{$scopeLabel}]."
        );
    }
}
