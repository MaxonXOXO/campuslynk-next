<?php

declare(strict_types=1);

namespace App\Modules\Students\Services;

use App\Core\Contracts\ScopeAuthorizerContract;
use App\Modules\Organisation\Contracts\BatchLookupContract;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class StudentScopeAuthorizer
{
    public function __construct(
        private readonly ScopeAuthorizerContract $scopeAuthorizer,
        private readonly BatchLookupContract $batchLookup,
    ) {}

    /**
     * Authorize an action on a target batch and return its batch info.
     *
     * @return array{
     *     id: string,
     *     department_id: string,
     *     department_code: string,
     *     department_scope_label: string,
     *     managing_department_scope_label: string,
     *     scope_label: string,
     *     start_year: int,
     *     current_semester: int,
     *     home_path: string,
     *     managing_path: string,
     *     is_active: bool
     * }
     */
    public function authorizeBatch(Authenticatable $actor, string $batchId, string $permission): array
    {
        $batch = $this->batchLookup->findBatch($batchId);
        if ($batch === null) {
            throw new NotFoundHttpException("Batch [{$batchId}] was not found.");
        }

        $resource = new BatchScopedResource($batch['home_path'], $batch['managing_path']);

        if (! $this->scopeAuthorizer->can($actor, $permission, $resource)) {
            throw new AuthorizationException("You do not have [{$permission}] permission for this batch.");
        }

        return $batch;
    }

    public function canGlobal(Authenticatable $actor, string $permission): bool
    {
        return $this->scopeAuthorizer->can($actor, $permission, null);
    }
}
