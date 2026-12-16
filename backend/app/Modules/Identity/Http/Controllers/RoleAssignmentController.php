<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Core\Http\ProblemDetails;
use App\Modules\Identity\Actions\AssignRoleAction;
use App\Modules\Identity\Actions\ReplaceRoleAction;
use App\Modules\Identity\Actions\RevokeRoleAction;
use App\Modules\Identity\Http\Requests\AssignRoleRequest;
use App\Modules\Identity\Http\Requests\ReplaceRoleRequest;
use App\Modules\Identity\Http\Requests\RevokeRoleAssignmentRequest;
use App\Modules\Identity\Http\Requests\RevokeRoleRequest;
use App\Modules\Identity\Http\Resources\RoleAssignmentResource;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\ScopeAuthorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

class RoleAssignmentController
{
    public function index(): JsonResponse
    {
        $roles = Role::whereRaw('is_active is true')->with('permissions')->get();

        return response()->json([
            'data' => $roles->map(fn (Role $r) => [
                'id' => $r->id,
                'key' => $r->key,
                'name' => $r->name,
                'scope_type' => $r->scope_type,
                'stream' => $r->stream,
                'is_singleton' => $r->is_singleton,
                'permissions' => $r->permissions->pluck('key')->all(),
            ]),
            'meta' => [
                'total' => $roles->count(),
            ],
        ]);
    }

    public function listAssignments(Request $request, ScopeAuthorizer $authorizer): JsonResponse
    {
        /** @var User $caller */
        $caller = $request->user();
        $query = $authorizer->scopeQuery(RoleAssignment::query(), $caller, 'identity.role.assign')
            ->with(['role', 'user', 'assignedByUser']);

        if ($request->has('user_id')) {
            $query->where('user_id', (string) $request->query('user_id'));
        }

        if ($request->has('role_key')) {
            $roleKey = (string) $request->query('role_key');
            $query->whereHas('role', fn ($q) => $q->where('key', $roleKey));
        }

        if ($request->has('scope_label')) {
            $query->where('scope_label', (string) $request->query('scope_label'));
        }

        if ($request->boolean('active_only', true)) {
            $query->whereRaw('is_active is true');
        }

        $assignments = $query->orderByDesc('created_at')->paginate(25);

        return response()->json([
            'data' => RoleAssignmentResource::collection($assignments->items()),
            'meta' => [
                'current_page' => $assignments->currentPage(),
                'last_page' => $assignments->lastPage(),
                'per_page' => $assignments->perPage(),
                'total' => $assignments->total(),
            ],
            'links' => [
                'self' => $request->fullUrl(),
            ],
        ]);
    }

    public function destroy(RevokeRoleAssignmentRequest $request, string $id, RevokeRoleAction $action): JsonResponse
    {
        /** @var User $revoker */
        $revoker = $request->user();

        /** @var RoleAssignment $assignment */
        $assignment = RoleAssignment::findOrFail($id);

        $reason = $request->validated('reason');
        $action->execute(
            revoker: $revoker,
            assignment: $assignment,
            reason: is_string($reason) ? $reason : null,
        );

        return response()->json([
            'data' => [
                'message' => 'Role assignment revoked successfully.',
                'assignment_id' => $assignment->id,
            ],
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    public function assign(AssignRoleRequest $request, AssignRoleAction $action): JsonResponse
    {
        /** @var User $assigner */
        $assigner = $request->user();

        /** @var User $targetUser */
        $targetUser = User::findOrFail((string) $request->validated('user_id'));

        /** @var Role $role */
        $role = Role::where('key', (string) $request->validated('role_key'))->firstOrFail();

        $validFrom = $request->validated('valid_from')
            ? Carbon::parse((string) $request->validated('valid_from'))
            : null;

        $validTo = $request->validated('valid_to')
            ? Carbon::parse((string) $request->validated('valid_to'))
            : null;

        try {
            $assignment = $action->execute(
                assigner: $assigner,
                targetUser: $targetUser,
                targetRole: $role,
                scopeType: (string) $request->validated('scope_type'),
                scopeLabel: (string) $request->validated('scope_label'),
                scopeId: $request->validated('scope_id') ? (string) $request->validated('scope_id') : null,
                validFrom: $validFrom,
                validTo: $validTo,
                orderRecord: $request->validated('order_record') ? (string) $request->validated('order_record') : null
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'type' => ProblemDetails::type('unprocessable'),
                'title' => 'Unprocessable Content',
                'status' => Response::HTTP_UNPROCESSABLE_ENTITY,
                'detail' => $e->getMessage(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY, ['Content-Type' => 'application/problem+json']);
        }

        $assignment->load(['role', 'user', 'assignedByUser']);

        return response()->json([
            'data' => new RoleAssignmentResource($assignment),
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ], Response::HTTP_CREATED);
    }

    public function replace(ReplaceRoleRequest $request, ReplaceRoleAction $action): JsonResponse
    {
        /** @var User $assigner */
        $assigner = $request->user();

        /** @var User $targetUser */
        $targetUser = User::findOrFail((string) $request->validated('user_id'));

        /** @var Role $role */
        $role = Role::where('key', (string) $request->validated('role_key'))->firstOrFail();

        try {
            $result = $action->execute(
                assigner: $assigner,
                targetUser: $targetUser,
                targetRole: $role,
                scopeType: (string) $request->validated('scope_type'),
                scopeLabel: (string) $request->validated('scope_label'),
                reason: (string) $request->validated('reason'),
                scopeId: $request->validated('scope_id') ? (string) $request->validated('scope_id') : null,
                orderRecord: $request->validated('order_record') ? (string) $request->validated('order_record') : null,
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'type' => ProblemDetails::type('unprocessable'),
                'title' => 'Unprocessable Content',
                'status' => Response::HTTP_UNPROCESSABLE_ENTITY,
                'detail' => $e->getMessage(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY, ['Content-Type' => 'application/problem+json']);
        }

        $result['assignment']->load(['role', 'user', 'assignedByUser']);

        return response()->json([
            'data' => new RoleAssignmentResource($result['assignment']),
            'meta' => [
                'previous_assignment_id' => $result['previous_assignment_id'],
                'timestamp' => now()->toIso8601String(),
            ],
        ], Response::HTTP_OK);
    }

    public function revoke(RevokeRoleRequest $request, RevokeRoleAction $action): JsonResponse
    {
        /** @var User $revoker */
        $revoker = $request->user();

        /** @var RoleAssignment $assignment */
        $assignment = RoleAssignment::findOrFail((string) $request->validated('assignment_id'));

        $action->execute(
            revoker: $revoker,
            assignment: $assignment
        );

        return response()->json([
            'data' => [
                'message' => 'Role assignment revoked successfully.',
            ],
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }
}
