<?php

declare(strict_types=1);

namespace App\Modules\Academics\Http\Controllers;

use App\Modules\Academics\Models\AcademicCalendarEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class AcademicCalendarEventController
{
    public function index(Request $request): JsonResponse
    {
        $query = AcademicCalendarEvent::query();

        if ($request->has('academic_year_id')) {
            $query->where('academic_year_id', $request->query('academic_year_id'));
        }
        if ($request->has('department_id')) {
            $query->where('department_id', $request->query('department_id'));
        }
        if ($request->has('event_type')) {
            $query->where('event_type', $request->query('event_type'));
        }

        $events = $query->orderBy('start_date')->get();

        return response()->json([
            'data' => $events,
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'academic_year_id' => ['required', 'string', Rule::exists('tenant.academic_years', 'id')],
            'department_id' => ['nullable', 'string', Rule::exists('tenant.departments', 'id')],
            'title' => ['required', 'string', 'max:255'],
            'event_type' => ['required', 'string', 'max:50'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'description' => ['nullable', 'string'],
        ]);

        $event = AcademicCalendarEvent::create($validated);

        return response()->json([
            'data' => $event,
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ], Response::HTTP_CREATED);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $event = AcademicCalendarEvent::findOrFail($id);

        $validated = $request->validate([
            'academic_year_id' => ['sometimes', 'string', Rule::exists('tenant.academic_years', 'id')],
            'department_id' => ['nullable', 'string', Rule::exists('tenant.departments', 'id')],
            'title' => ['sometimes', 'string', 'max:255'],
            'event_type' => ['sometimes', 'string', 'max:50'],
            'start_date' => ['sometimes', 'date'],
            'end_date' => ['sometimes', 'date', 'after_or_equal:start_date'],
            'description' => ['nullable', 'string'],
        ]);

        $event->update($validated);

        return response()->json([
            'data' => $event,
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $event = AcademicCalendarEvent::findOrFail($id);
        $event->delete();

        return response()->json([
            'data' => null,
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }
}
