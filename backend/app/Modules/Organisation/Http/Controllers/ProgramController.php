<?php

declare(strict_types=1);

namespace App\Modules\Organisation\Http\Controllers;

use App\Core\Audit\ScopedActivity;
use App\Core\Contracts\ScopeAuthorizerContract;
use App\Core\Http\ProblemDetails;
use App\Modules\Organisation\Actions\CreateProgramAction;
use App\Modules\Organisation\Actions\DeleteProgramAction;
use App\Modules\Organisation\Actions\UpdateProgramAction;
use App\Modules\Organisation\Models\Department;
use App\Modules\Organisation\Models\Program;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ProgramController
{
    public function __construct(
        protected ScopeAuthorizerContract $authorizer
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();

        $visibleDepartmentIds = Department::visibleTo($user, 'organisation.batch.view')->pluck('id');

        $query = Program::query()->whereIn('department_id', $visibleDepartmentIds);

        if ($request->has('department_id')) {
            $query->where('department_id', (string) $request->query('department_id'));
        }

        $programs = $query->orderBy('code')->get();

        return response()->json([
            'data' => $programs->map(fn (Program $p) => [
                'id' => $p->id,
                'department_id' => $p->department_id,
                'code' => $p->code,
                'name' => $p->name,
                'duration_semesters' => $p->duration_semesters,
                'scope_label' => $p->scope_label,
            ]),
            'meta' => [
                'total' => $programs->count(),
            ],
            'links' => [
                'self' => $request->fullUrl(),
            ],
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();

        /** @var Program $program */
        $program = Program::with('department')->findOrFail($id);

        if (! $this->authorizer->can($user, 'organisation.batch.view', $program->department)) {
            return response()->json([
                'type' => ProblemDetails::type('forbidden'),
                'title' => 'Forbidden',
                'status' => 403,
                'detail' => 'You do not have permission to view this program.',
            ], 403, ['Content-Type' => 'application/problem+json']);
        }

        return response()->json([
            'data' => [
                'id' => $program->id,
                'department_id' => $program->department_id,
                'code' => $program->code,
                'name' => $program->name,
                'duration_semesters' => $program->duration_semesters,
                'scope_label' => $program->scope_label,
            ],
            'links' => [
                'self' => url("/api/v1/programs/{$program->id}"),
            ],
        ]);
    }

    public function store(Request $request, CreateProgramAction $action): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();

        $validated = $request->validate([
            'department_id' => ['required', 'string', 'max:36'],
            'code' => ['required', 'string', 'max:16'],
            'name' => ['required', 'string', 'max:255'],
            'duration_semesters' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);

        /** @var Department $department */
        $department = Department::findOrFail((string) $validated['department_id']);

        if (! $this->authorizer->can($user, 'organisation.program.manage', $department)) {
            return response()->json([
                'type' => ProblemDetails::type('forbidden'),
                'title' => 'Forbidden',
                'status' => 403,
                'detail' => 'You do not have permission to create a program for this department.',
            ], 403, ['Content-Type' => 'application/problem+json']);
        }

        $program = $action->execute(
            departmentId: (string) $validated['department_id'],
            code: (string) $validated['code'],
            name: (string) $validated['name'],
            durationSemesters: (int) ($validated['duration_semesters'] ?? 6)
        );

        return response()->json([
            'data' => [
                'id' => $program->id,
                'department_id' => $program->department_id,
                'code' => $program->code,
                'name' => $program->name,
                'duration_semesters' => $program->duration_semesters,
                'scope_label' => $program->scope_label,
            ],
            'links' => [
                'self' => url("/api/v1/programs/{$program->id}"),
            ],
        ], Response::HTTP_CREATED);
    }

    public function update(Request $request, string $id, UpdateProgramAction $action): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();

        /** @var Program $program */
        $program = Program::with('department')->findOrFail($id);

        if (! $this->authorizer->can($user, 'organisation.program.manage', $program->department)) {
            return response()->json([
                'type' => ProblemDetails::type('forbidden'),
                'title' => 'Forbidden',
                'status' => 403,
                'detail' => 'You do not have permission to update this program.',
            ], 403, ['Content-Type' => 'application/problem+json']);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'duration_semesters' => ['sometimes', 'integer', 'min:1', 'max:12'],
        ]);

        $updated = $action->execute($program, $validated);

        return response()->json([
            'data' => [
                'id' => $updated->id,
                'department_id' => $updated->department_id,
                'code' => $updated->code,
                'name' => $updated->name,
                'duration_semesters' => $updated->duration_semesters,
                'scope_label' => $updated->scope_label,
            ],
            'links' => [
                'self' => url("/api/v1/programs/{$updated->id}"),
            ],
        ]);
    }

    public function destroy(Request $request, string $id, DeleteProgramAction $action): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();

        /** @var Program $program */
        $program = Program::with('department')->findOrFail($id);

        if (! $this->authorizer->can($user, 'organisation.program.manage', $program->department)) {
            return response()->json([
                'type' => ProblemDetails::type('forbidden'),
                'title' => 'Forbidden',
                'status' => 403,
                'detail' => 'You do not have permission to delete this program.',
            ], 403, ['Content-Type' => 'application/problem+json']);
        }

        ScopedActivity::log(
            'organisation',
            departmentScopeLabel: $program->department->scope_label,
        )
            ->performedOn($program)
            ->causedBy((string) $user->getAuthIdentifier())
            ->log("Deleted program [{$program->code}].");

        $action->execute($program);

        return response()->json([
            'data' => [
                'message' => 'Program deleted successfully.',
            ],
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }
}
