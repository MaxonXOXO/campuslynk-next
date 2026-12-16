<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\ScopeAuthorizer;
use App\Modules\Identity\Services\StaffPoolScopeResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class GetStaffPickerAction
{
    public const int DEFAULT_PER_PAGE = 15;

    public const int MAX_PER_PAGE = 25;

    public function __construct(
        private readonly ScopeAuthorizer $authorizer,
        private readonly StaffPoolScopeResolver $poolScope,
    ) {}

    /**
     * @return array{
     *     data: list<array{
     *         id: string,
     *         name: string,
     *         department: array{id: string, code: string, name: string, scope_label: string}|null,
     *         designations: list<string>
     *     }>,
     *     meta: array{
     *         current_page: int,
     *         last_page: int,
     *         per_page: int,
     *         total: int,
     *         pool_scope: string
     *     }
     * }
     */
    public function execute(User $actor, string $search, int $perPage = self::DEFAULT_PER_PAGE): array
    {
        $poolScope = $this->poolScope->currentPoolScope();
        $cappedPerPage = min(max($perPage, 1), self::MAX_PER_PAGE);

        $query = $poolScope === StaffPoolScopeResolver::SCOPE_DEPARTMENT
            ? $this->authorizer->scopeQuery(User::query(), $actor, 'identity.role.assign')
            : User::query();

        $needle = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($search)).'%';

        $paginator = $query
            ->where('users.type', 'staff')
            ->where('users.status', 'active')
            ->where(static function (Builder $q) use ($needle): void {
                $q->where('users.name', 'ILIKE', $needle)
                    ->orWhere('users.registration_number', 'ILIKE', $needle);
            })
            ->with([
                'roleAssignments' => static fn ($q) => $q->active()->with('role'),
                'staffProfile',
            ])
            ->orderBy('users.name')
            ->paginate($cappedPerPage);

        /** @var list<User> $users */
        $users = $paginator->items();

        /** @var list<string> $deptScopeLabels */
        $deptScopeLabels = [];
        /** @var list<string> $requestedDeptIds */
        $requestedDeptIds = [];

        foreach ($users as $user) {
            foreach ($user->roleAssignments as $assignment) {
                if ($assignment->scope_type === 'department') {
                    $deptScopeLabels[] = $assignment->scope_label;
                }
            }
            $reqId = $user->staffProfile?->requested_department_id;
            if (is_string($reqId) && $reqId !== '') {
                $requestedDeptIds[] = $reqId;
            }
        }

        $deptByLabel = [];
        $deptById = [];
        if ($deptScopeLabels !== [] || $requestedDeptIds !== []) {
            $deptRows = DB::connection('tenant')
                ->table('departments')
                ->select(['id', 'code', 'name', 'scope_label'])
                ->where(static function ($q) use ($deptScopeLabels, $requestedDeptIds): void {
                    $applied = false;
                    if ($deptScopeLabels !== []) {
                        $q->whereIn('scope_label', array_values(array_unique($deptScopeLabels)));
                        $applied = true;
                    }
                    if ($requestedDeptIds !== []) {
                        if ($applied) {
                            $q->orWhereIn('id', array_values(array_unique($requestedDeptIds)));
                        } else {
                            $q->whereIn('id', array_values(array_unique($requestedDeptIds)));
                        }
                    }
                })
                ->get();

            foreach ($deptRows as $row) {
                $mapped = [
                    'id' => (string) $row->id,
                    'code' => (string) $row->code,
                    'name' => (string) $row->name,
                    'scope_label' => (string) $row->scope_label,
                ];
                $deptByLabel[$mapped['scope_label']] = $mapped;
                $deptById[$mapped['id']] = $mapped;
            }
        }

        $items = [];
        foreach ($users as $user) {
            $department = null;
            foreach ($user->roleAssignments as $assignment) {
                if ($assignment->scope_type === 'department' && isset($deptByLabel[$assignment->scope_label])) {
                    $department = $deptByLabel[$assignment->scope_label];
                    break;
                }
            }

            if ($department === null) {
                $reqId = $user->staffProfile?->requested_department_id;
                if (is_string($reqId) && isset($deptById[$reqId])) {
                    $department = $deptById[$reqId];
                }
            }

            /** @var list<string> $designations */
            $designations = $user->roleAssignments
                ->map(static fn (RoleAssignment $a): string => $a->role->name)
                ->unique()
                ->values()
                ->all();

            $items[] = [
                'id' => $user->id,
                'name' => $user->name,
                'department' => $department,
                'designations' => $designations,
            ];
        }

        return [
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'pool_scope' => $poolScope,
            ],
        ];
    }
}
