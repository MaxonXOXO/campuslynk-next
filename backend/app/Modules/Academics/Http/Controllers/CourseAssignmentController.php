<?php

declare(strict_types=1);

namespace App\Modules\Academics\Http\Controllers;

use App\Modules\Academics\Models\CourseAssignment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class CourseAssignmentController
{
    public function index(Request $request): JsonResponse
    {
        $query = CourseAssignment::query();

        if ($request->has('course_offering_id')) {
            $query->where('course_offering_id', $request->query('course_offering_id'));
        }
        if ($request->has('staff_user_id')) {
            $query->where('staff_user_id', $request->query('staff_user_id'));
        }

        $assignments = $query->get()->map(function (CourseAssignment $assignment): array {
            $staff = DB::connection('tenant')
                ->table('users')
                ->where('id', $assignment->staff_user_id)
                ->first();

            return [
                'id' => $assignment->id,
                'course_offering_id' => $assignment->course_offering_id,
                'staff_user_id' => $assignment->staff_user_id,
                'sub_batch_id' => $assignment->sub_batch_id,
                'role' => $assignment->role,
                'is_active' => $assignment->is_active,
                'created_at' => $assignment->created_at,
                'updated_at' => $assignment->updated_at,
                'staff_name' => $staff?->name,
                'staff_email' => $staff?->email,
            ];
        });

        return response()->json([
            'data' => $assignments,
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'course_offering_id' => ['required', 'string', Rule::exists('tenant.course_offerings', 'id')],
            'staff_user_id' => ['required', 'string', Rule::exists('tenant.users', 'id')],
            'sub_batch_id' => ['nullable', 'string', Rule::exists('tenant.sub_batches', 'id')],
            'role' => ['required', 'string', 'max:50'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $assignment = CourseAssignment::create($validated);

        return response()->json([
            'data' => $assignment,
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ], Response::HTTP_CREATED);
    }

    public function destroy(string $id): JsonResponse
    {
        $assignment = CourseAssignment::findOrFail($id);
        $assignment->delete();

        return response()->json([
            'data' => null,
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }
}
