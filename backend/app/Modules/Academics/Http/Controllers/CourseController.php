<?php

declare(strict_types=1);

namespace App\Modules\Academics\Http\Controllers;

use App\Modules\Academics\Models\Course;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class CourseController
{
    public function index(Request $request): JsonResponse
    {
        $query = Course::query();

        if ($request->has('regulation_id')) {
            $query->where('regulation_id', $request->query('regulation_id'));
        }
        if ($request->has('department_id')) {
            $query->where('department_id', $request->query('department_id'));
        }
        if ($request->has('semester')) {
            $query->where('semester', (int) $request->query('semester'));
        }
        if ($request->has('course_type')) {
            $query->where('course_type', $request->query('course_type'));
        }
        if ($request->boolean('active_only')) {
            $query->whereRaw('is_active is true');
        }

        $courses = $query->orderBy('code')->get();

        return response()->json([
            'data' => $courses,
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'regulation_id' => ['required', 'string', Rule::exists('tenant.regulations', 'id')],
            'department_id' => ['required', 'string', Rule::exists('tenant.departments', 'id')],
            'code' => ['required', 'string', 'max:50'],
            'name' => ['required', 'string', 'max:255'],
            'short_name' => ['nullable', 'string', 'max:100'],
            'course_type' => ['required', 'string', Rule::in(['theory', 'practical', 'practicum', 'workshop', 'drawing', 'seminar', 'project', 'language', 'activity', 'audit'])],
            'semester' => ['required', 'integer', 'min:1', 'max:12'],
            'credits' => ['required', 'numeric', 'min:0'],
            'hours_per_week' => ['required', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $course = Course::create($validated);

        return response()->json([
            'data' => $course,
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ], Response::HTTP_CREATED);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $course = Course::findOrFail($id);

        $validated = $request->validate([
            'regulation_id' => ['sometimes', 'string', Rule::exists('tenant.regulations', 'id')],
            'department_id' => ['sometimes', 'string', Rule::exists('tenant.departments', 'id')],
            'code' => ['sometimes', 'string', 'max:50'],
            'name' => ['sometimes', 'string', 'max:255'],
            'short_name' => ['nullable', 'string', 'max:100'],
            'course_type' => ['sometimes', 'string', Rule::in(['theory', 'practical', 'practicum', 'workshop', 'drawing', 'seminar', 'project', 'language', 'activity', 'audit'])],
            'semester' => ['sometimes', 'integer', 'min:1', 'max:12'],
            'credits' => ['sometimes', 'numeric', 'min:0'],
            'hours_per_week' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $course->update($validated);

        return response()->json([
            'data' => $course,
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $course = Course::findOrFail($id);
        $course->delete();

        return response()->json([
            'data' => null,
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }
}
