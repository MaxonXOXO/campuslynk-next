<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Contracts\ScopeAssignmentLookupContract;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use Illuminate\Database\Eloquent\Collection;

class ScopeAssignmentLookup implements ScopeAssignmentLookupContract
{
    /**
     * @param  list<string>  $roleKeys
     * @return list<array{id: string, user_id: string, user_name: string, role_key: string}>
     */
    public function findActiveAssignmentsForScope(string $scopeLabel, array $roleKeys): array
    {
        if ($roleKeys === []) {
            return [];
        }

        $roleIds = Role::whereIn('key', $roleKeys)->pluck('id');

        if ($roleIds->isEmpty()) {
            return [];
        }

        /** @var Collection<int, RoleAssignment> $assignments */
        $assignments = RoleAssignment::with(['user', 'role'])
            ->whereIn('role_id', $roleIds)
            ->where('scope_label', $scopeLabel)
            ->whereRaw('is_active is true')
            ->orderBy('id')
            ->get();

        $result = [];
        foreach ($assignments as $assignment) {
            $result[] = [
                'id' => $assignment->id,
                'user_id' => $assignment->user_id,
                'user_name' => (string) ($assignment->user->name ?? ''),
                'role_key' => (string) ($assignment->role->key ?? ''),
            ];
        }

        return $result;
    }
}

