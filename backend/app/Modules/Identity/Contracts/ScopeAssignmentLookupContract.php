<?php

declare(strict_types=1);

namespace App\Modules\Identity\Contracts;

interface ScopeAssignmentLookupContract
{
    /**
     * Find active role assignments bound to the given exact scope label and role keys.
     *
     * @param  list<string>  $roleKeys
     * @return list<array{id: string, user_id: string, user_name: string, role_key: string}>
     */
    public function findActiveAssignmentsForScope(string $scopeLabel, array $roleKeys): array;
}

