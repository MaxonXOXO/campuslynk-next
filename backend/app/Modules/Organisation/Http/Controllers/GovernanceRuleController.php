<?php

declare(strict_types=1);

namespace App\Modules\Organisation\Http\Controllers;

use App\Core\Contracts\ScopeAuthorizerContract;
use App\Core\Http\ProblemDetails;
use App\Modules\Organisation\Actions\CreateGovernanceRuleAction;
use App\Modules\Organisation\Actions\DeleteGovernanceRuleAction;
use App\Modules\Organisation\Actions\UpdateGovernanceRuleAction;
use App\Modules\Organisation\Models\Batch;
use App\Modules\Organisation\Models\Department;
use App\Modules\Organisation\Models\DepartmentSemesterGovernance;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class GovernanceRuleController
{
    public function __construct(
        protected ScopeAuthorizerContract $authorizer
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();

        /** @var list<string> $visibleDepartmentIds */
        $visibleDepartmentIds = Department::visibleTo($user, 'organisation.batch.view')
            ->pluck('id')
            ->map(fn ($id): string => (string) $id)
            ->all();

        $rules = DepartmentSemesterGovernance::with(['homeDepartment', 'managingDepartment'])
            ->whereIn('home_department_id', $visibleDepartmentIds)
            ->orderBy('semester_from')
            ->get();

        $activeBatches = DepartmentSemesterGovernance::activeBatchesForHomeDepartmentsQuery($visibleDepartmentIds)
            ->withCount('subBatches')
            ->get(['id', 'home_department_id', 'current_semester']);

        return response()->json([
            'data' => $rules->map(function (DepartmentSemesterGovernance $r) use ($activeBatches): array {
                $matchingBatches = $activeBatches->filter(
                    fn (Batch $b): bool => $b->home_department_id === $r->home_department_id
                        && $r->matchesSemester($b->current_semester)
                );

                return [
                    'id' => $r->id,
                    'home_department_id' => $r->home_department_id,
                    'home_department_code' => $r->homeDepartment->code,
                    'semester_from' => $r->semester_from,
                    'semester_to' => $r->semester_to,
                    'managing_department_id' => $r->managing_department_id,
                    'managing_department_code' => $r->managingDepartment->code,
                    'affected_batches_count' => $matchingBatches->count(),
                    'affected_sub_batches_count' => (int) $matchingBatches->sum('sub_batches_count'),
                ];
            }),
            'meta' => [
                'total' => $rules->count(),
            ],
            'links' => [
                'self' => $request->fullUrl(),
            ],
        ]);
    }

    public function impactPreview(Request $request): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();

        if ($request->filled('rule_id')) {
            /** @var DepartmentSemesterGovernance $rule */
            $rule = DepartmentSemesterGovernance::with('homeDepartment')->findOrFail((string) $request->query('rule_id'));

            if (! $this->authorizer->can($user, 'organisation.governance.manage', $rule->homeDepartment)) {
                return response()->json([
                    'type' => ProblemDetails::type('forbidden'),
                    'title' => 'Forbidden',
                    'status' => 403,
                    'detail' => 'You do not have permission to preview governance impact for this department.',
                ], 403, ['Content-Type' => 'application/problem+json']);
            }

            $activeBatches = DepartmentSemesterGovernance::activeBatchesForHomeDepartmentsQuery([$rule->home_department_id])
                ->withCount('subBatches')
                ->get(['id', 'home_department_id', 'managing_department_id', 'current_semester']);

            $affected = $activeBatches->filter(
                fn (Batch $b): bool => $rule->matchesSemester($b->current_semester)
                    && $b->managing_department_id !== $rule->home_department_id
            );

            return response()->json([
                'data' => [
                    'action' => 'delete',
                    'home_department_id' => $rule->home_department_id,
                    'semester_from' => $rule->semester_from,
                    'semester_to' => $rule->semester_to,
                    'affected_batches_count' => $affected->count(),
                    'affected_sub_batches_count' => (int) $affected->sum('sub_batches_count'),
                    'fallback_to_home_count' => $affected->count(),
                ],
                'meta' => [
                    'timestamp' => now()->toIso8601String(),
                ],
                'links' => [
                    'self' => $request->fullUrl(),
                ],
            ]);
        }

        /** @var array{home_department_id: string, managing_department_id: string, semester_from: int, semester_to: int} $validated */
        $validated = $request->validate([
            'home_department_id' => ['required', 'string', 'exists:tenant.departments,id'],
            'managing_department_id' => ['required', 'string', 'exists:tenant.departments,id'],
            'semester_from' => ['required', 'integer', 'min:1', 'max:6'],
            'semester_to' => ['required', 'integer', 'min:1', 'max:6', 'gte:semester_from'],
        ]);

        /** @var Department $homeDepartment */
        $homeDepartment = Department::findOrFail($validated['home_department_id']);

        if (! $this->authorizer->can($user, 'organisation.governance.manage', $homeDepartment)) {
            return response()->json([
                'type' => ProblemDetails::type('forbidden'),
                'title' => 'Forbidden',
                'status' => 403,
                'detail' => 'You do not have permission to preview governance impact for this department.',
            ], 403, ['Content-Type' => 'application/problem+json']);
        }

        $semFrom = (int) $validated['semester_from'];
        $semTo = (int) $validated['semester_to'];
        $managingDeptId = (string) $validated['managing_department_id'];

        $activeBatches = DepartmentSemesterGovernance::activeBatchesForHomeDepartmentsQuery([$homeDepartment->id])
            ->withCount('subBatches')
            ->get(['id', 'home_department_id', 'managing_department_id', 'current_semester']);

        $affected = $activeBatches->filter(
            fn (Batch $b): bool => $b->current_semester >= $semFrom
                && $b->current_semester <= $semTo
                && $b->managing_department_id !== $managingDeptId
        );

        return response()->json([
            'data' => [
                'action' => 'create',
                'home_department_id' => $homeDepartment->id,
                'semester_from' => $semFrom,
                'semester_to' => $semTo,
                'affected_batches_count' => $affected->count(),
                'affected_sub_batches_count' => (int) $affected->sum('sub_batches_count'),
                'fallback_to_home_count' => 0,
            ],
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
            'links' => [
                'self' => $request->fullUrl(),
            ],
        ]);
    }

    public function store(Request $request, CreateGovernanceRuleAction $action): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();

        /** @var array{home_department_id: string, managing_department_id: string, semester_from: int, semester_to: int} $validated */
        $validated = $request->validate([
            'home_department_id' => ['required', 'string', 'exists:tenant.departments,id'],
            'managing_department_id' => ['required', 'string', 'exists:tenant.departments,id'],
            'semester_from' => ['required', 'integer', 'min:1', 'max:6'],
            'semester_to' => ['required', 'integer', 'min:1', 'max:6', 'gte:semester_from'],
        ]);

        /** @var Department $homeDepartment */
        $homeDepartment = Department::findOrFail($validated['home_department_id']);

        if (! $this->authorizer->can($user, 'organisation.governance.manage', $homeDepartment)) {
            return response()->json([
                'type' => ProblemDetails::type('forbidden'),
                'title' => 'Forbidden',
                'status' => 403,
                'detail' => 'You do not have permission to create a governance rule for this department.',
            ], 403, ['Content-Type' => 'application/problem+json']);
        }

        $rule = $action->execute(
            homeDepartmentId: $homeDepartment->id,
            semesterFrom: (int) $validated['semester_from'],
            semesterTo: (int) $validated['semester_to'],
            managingDepartmentId: (string) $validated['managing_department_id'],
            actor: $user,
        );

        return response()->json([
            'data' => [
                'id' => $rule->id,
                'home_department_id' => $rule->home_department_id,
                'semester_from' => $rule->semester_from,
                'semester_to' => $rule->semester_to,
                'managing_department_id' => $rule->managing_department_id,
            ],
            'meta' => [
                'timestamp' => now()->toIso8601String(),
                'message' => 'Governance rule created successfully.',
            ],
            'links' => [
                'self' => url("/api/v1/governance-rules/{$rule->id}"),
            ],
        ], Response::HTTP_CREATED);
    }

    public function update(Request $request, string $id, UpdateGovernanceRuleAction $action): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();

        /** @var DepartmentSemesterGovernance $rule */
        $rule = DepartmentSemesterGovernance::with('homeDepartment')->findOrFail($id);

        if (! $this->authorizer->can($user, 'organisation.governance.manage', $rule->homeDepartment)) {
            return response()->json([
                'type' => ProblemDetails::type('forbidden'),
                'title' => 'Forbidden',
                'status' => 403,
                'detail' => 'You do not have permission to update this governance rule.',
            ], 403, ['Content-Type' => 'application/problem+json']);
        }

        /** @var array{managing_department_id?: string, semester_from?: int, semester_to?: int} $validated */
        $validated = $request->validate([
            'managing_department_id' => ['sometimes', 'string', 'exists:tenant.departments,id'],
            'semester_from' => ['sometimes', 'integer', 'min:1', 'max:6'],
            'semester_to' => ['sometimes', 'integer', 'min:1', 'max:6'],
        ]);

        $rule = $action->execute(
            rule: $rule,
            managingDepartmentId: $validated['managing_department_id'] ?? $rule->managing_department_id,
            semesterFrom: $validated['semester_from'] ?? null,
            semesterTo: $validated['semester_to'] ?? null,
            actor: $user,
        );

        return response()->json([
            'data' => [
                'id' => $rule->id,
                'home_department_id' => $rule->home_department_id,
                'semester_from' => $rule->semester_from,
                'semester_to' => $rule->semester_to,
                'managing_department_id' => $rule->managing_department_id,
            ],
            'meta' => [
                'timestamp' => now()->toIso8601String(),
                'message' => 'Governance rule updated successfully.',
            ],
            'links' => [
                'self' => url("/api/v1/governance-rules/{$rule->id}"),
            ],
        ]);
    }

    public function destroy(Request $request, string $id, DeleteGovernanceRuleAction $action): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();

        /** @var DepartmentSemesterGovernance $rule */
        $rule = DepartmentSemesterGovernance::with('homeDepartment')->findOrFail($id);

        if (! $this->authorizer->can($user, 'organisation.governance.manage', $rule->homeDepartment)) {
            return response()->json([
                'type' => ProblemDetails::type('forbidden'),
                'title' => 'Forbidden',
                'status' => 403,
                'detail' => 'You do not have permission to delete this governance rule.',
            ], 403, ['Content-Type' => 'application/problem+json']);
        }

        $action->execute($rule, $user);

        return response()->json([
            'data' => [
                'message' => 'Governance rule deleted successfully.',
            ],
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }
}
