<?php

declare(strict_types=1);

namespace App\Modules\Students\Http\Controllers;

use App\Core\Http\ProblemDetails;
use App\Modules\Students\Actions\CreateStudentAction;
use App\Modules\Students\Actions\ListStudentsAction;
use App\Modules\Students\Actions\ResetStudentCredentialsAction;
use App\Modules\Students\Actions\ShowStudentAction;
use App\Modules\Students\Actions\UpdateStudentAction;
use App\Modules\Students\Exceptions\StudentConflictException;
use App\Modules\Students\Http\Requests\CreateStudentRequest;
use App\Modules\Students\Http\Requests\UpdateStudentRequest;
use App\Modules\Students\Http\Resources\StudentResource;
use App\Modules\Students\Models\Student;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class StudentController
{
    public function index(Request $request, ListStudentsAction $action): JsonResponse
    {
        /** @var Authenticatable $actor */
        $actor = $request->user();
        $batchId = (string) $request->query('batch_id', '');
        abort_if($batchId === '', 422, 'batch_id query parameter is required.');

        $search = $request->query('search');
        $perPage = min(max((int) $request->query('per_page', '25'), 1), 100);

        $paginator = $action->execute(
            actor: $actor,
            batchId: $batchId,
            search: is_string($search) ? $search : null,
            perPage: $perPage,
        );

        return response()->json([
            'data' => StudentResource::collection($paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'timestamp' => now()->toIso8601String(),
            ],
            'links' => [
                'self' => $request->fullUrl(),
                'next' => $paginator->nextPageUrl(),
                'prev' => $paginator->previousPageUrl(),
            ],
        ]);
    }

    public function store(CreateStudentRequest $request, CreateStudentAction $action): JsonResponse
    {
        /** @var Authenticatable $actor */
        $actor = $request->user();

        try {
            $result = $action->execute($actor, $request->validated());
        } catch (StudentConflictException $e) {
            return ProblemDetails::response(
                title: 'Student Conflict',
                detail: $e->getMessage(),
                status: $e->status,
                type: ProblemDetails::type($e->slug),
            );
        }

        return response()->json([
            'data' => new StudentResource($result['student']),
            'meta' => [
                'warnings' => $result['warnings'],
                'timestamp' => now()->toIso8601String(),
            ],
            'links' => [
                'self' => url("/api/v1/students/{$result['student']->id}"),
            ],
        ], Response::HTTP_CREATED);
    }

    public function show(Request $request, Student $student, ShowStudentAction $action): JsonResponse
    {
        /** @var Authenticatable $actor */
        $actor = $request->user();

        try {
            $loaded = $action->execute($actor, $student);
        } catch (StudentConflictException $e) {
            return ProblemDetails::response(
                title: 'Student Error',
                detail: $e->getMessage(),
                status: $e->status,
                type: ProblemDetails::type($e->slug),
            );
        }

        return response()->json([
            'data' => new StudentResource($loaded),
            'meta' => ['timestamp' => now()->toIso8601String()],
            'links' => ['self' => url("/api/v1/students/{$loaded->id}")],
        ]);
    }

    public function update(UpdateStudentRequest $request, Student $student, UpdateStudentAction $action): JsonResponse
    {
        /** @var Authenticatable $actor */
        $actor = $request->user();

        try {
            $result = $action->execute($actor, $student, $request->validated());
        } catch (StudentConflictException $e) {
            return ProblemDetails::response(
                title: 'Student Conflict',
                detail: $e->getMessage(),
                status: $e->status,
                type: ProblemDetails::type($e->slug),
            );
        }

        return response()->json([
            'data' => new StudentResource($result['student']),
            'meta' => [
                'warnings' => $result['warnings'],
                'timestamp' => now()->toIso8601String(),
            ],
            'links' => ['self' => url("/api/v1/students/{$result['student']->id}")],
        ]);
    }

    public function resetCredentials(
        Request $request,
        Student $student,
        ResetStudentCredentialsAction $action,
    ): JsonResponse {
        /** @var Authenticatable $actor */
        $actor = $request->user();

        try {
            $result = $action->execute($actor, $student);
        } catch (StudentConflictException $e) {
            return ProblemDetails::response(
                title: 'Student Error',
                detail: $e->getMessage(),
                status: $e->status,
                type: ProblemDetails::type($e->slug),
            );
        }

        return response()->json([
            'data' => $result,
            'meta' => ['timestamp' => now()->toIso8601String()],
            'links' => ['self' => url("/api/v1/students/{$student->id}/reset-credentials")],
        ]);
    }
}
