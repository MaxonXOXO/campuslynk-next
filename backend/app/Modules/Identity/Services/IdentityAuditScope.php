<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use App\Modules\Organisation\Contracts\ScopeDirectoryContract;

final class IdentityAuditScope
{
    /**
     * Resolve department_scope_label and batch_scope_label for a RoleAssignment.
     *
     * @return array{0: string|null, 1: string|null}
     */
    public static function forRoleAssignment(RoleAssignment $assignment): array
    {
        if ($assignment->scope_type === 'department') {
            return [$assignment->scope_label, null];
        }

        if ($assignment->scope_type === 'batch') {
            $deptLabel = self::departmentForBatchScope($assignment->scope_label);

            return [$deptLabel, $assignment->scope_label];
        }

        return [null, null];
    }

    /**
     * Resolve department_scope_label for a batch scope_label via ScopeDirectoryContract.
     */
    public static function departmentForBatchScope(string $batchScopeLabel): ?string
    {
        /** @var ScopeDirectoryContract $scopeDirectory */
        $scopeDirectory = app(ScopeDirectoryContract::class);
        $row = $scopeDirectory->query()
            ->where('scope_type', 'batch')
            ->where('scope_label', $batchScopeLabel)
            ->first(['managing_path']);

        if ($row === null || ! is_string($row->managing_path ?? null)) {
            return null;
        }

        $parts = explode('.', $row->managing_path);

        return isset($parts[2]) && str_starts_with($parts[2], 'd_') ? $parts[2] : null;
    }

    /**
     * Resolve department_scope_label for a User (active department assignment or requested_department_id).
     */
    public static function departmentForUser(User $user): ?string
    {
        $deptAssignment = RoleAssignment::query()
            ->active()
            ->where('user_id', $user->id)
            ->where('scope_type', 'department')
            ->first(['scope_label']);

        if ($deptAssignment !== null) {
            return $deptAssignment->scope_label;
        }

        $requestedDeptId = $user->staffProfile?->requested_department_id;
        if (is_string($requestedDeptId) && $requestedDeptId !== '') {
            /** @var ScopeDirectoryContract $scopeDirectory */
            $scopeDirectory = app(ScopeDirectoryContract::class);
            $row = $scopeDirectory->query()
                ->where('scope_type', 'department')
                ->where('scope_id', $requestedDeptId)
                ->first(['scope_label']);

            if ($row !== null && is_string($row->scope_label ?? null)) {
                return $row->scope_label;
            }
        }

        return null;
    }
}
