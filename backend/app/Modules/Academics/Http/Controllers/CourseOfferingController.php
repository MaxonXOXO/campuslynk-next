<?php

declare(strict_types=1);

namespace App\Modules\Academics\Http\Controllers;

use App\Modules\Academics\Models\CourseOffering;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class CourseOfferingController
{
    public function index(Request $request): JsonResponse
    {
        $query = CourseOffering::query()
            ->with(['course'])
            ->withCount(['assignments']);

        if ($request->has('academic_year_id')) {
            $query->where('academic_year_id', $request->query('academic_year_id'));
        }
        if ($request->has('batch_id')) {
            $query->where('batch_id', $request->query('batch_id'));
        }
        if ($request->has('semester')) {
            $query->where('semester', (int) $request->query('semester'));
        }
        if ($request->has('status')) {
            $query->where('status', $request->query('status'));
        }

        $offerings = $query->get()->map(function (CourseOffering $offering): array {
            return [
                'id' => $offering->id,
                'academic_year_id' => $offering->academic_year_id,
                'batch_id' => $offering->batch_id,
                'course_id' => $offering->course_id,
                'semester' => $offering->semester,
                'status' => $offering->status,
                'created_at' => $offering->created_at,
                'updated_at' => $offering->updated_at,
                'course_code' => $offering->course?->code,
                'course_name' => $offering->course?->name,
                'course_type' => $offering->course?->course_type,
                'assignments_count' => $offering->assignments_count,
            ];
        });

        return response()->json([
            'data' => $offerings,
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'academic_year_id' => ['required', 'string', Rule::exists('tenant.academic_years', 'id')],
            'batch_id' => ['required', 'string', Rule::exists('tenant.batches', 'id')],
            'course_id' => ['required', 'string', Rule::exists('tenant.courses', 'id')],
            'semester' => ['required', 'integer', 'min:1', 'max:12'],
            'status' => ['required', 'string', 'max:50'],
        ]);

        $offering = CourseOffering::create($validated);

        return response()->json([
            'data' => $offering,
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ], Response::HTTP_CREATED);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $offering = CourseOffering::findOrFail($id);

        $validated = $request->validate([
            'academic_year_id' => ['sometimes', 'string', Rule::exists('tenant.academic_years', 'id')],
            'batch_id' => ['sometimes', 'string', Rule::exists('tenant.batches', 'id')],
            'course_id' => ['sometimes', 'string', Rule::exists('tenant.courses', 'id')],
            'semester' => ['sometimes', 'integer', 'min:1', 'max:12'],
            'status' => ['sometimes', 'string', 'max:50'],
        ]);

        $offering->update($validated);

        return response()->json([
            'data' => $offering,
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $offering = CourseOffering::findOrFail($id);
        $offering->delete();

        return response()->json([
            'data' => null,
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }
}
