<?php

declare(strict_types=1);

namespace App\Modules\Academics\Http\Controllers;

use App\Modules\Academics\Actions\SaveTimetableSlotAction;
use App\Modules\Academics\Models\TimetableSlot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class TimetableSlotController
{
    public function index(Request $request): JsonResponse
    {
        $query = TimetableSlot::query()
            ->with(['courseOffering.course']);

        if ($request->has('academic_year_id')) {
            $query->where('academic_year_id', $request->query('academic_year_id'));
        }
        if ($request->has('batch_id')) {
            $query->where('batch_id', $request->query('batch_id'));
        }
        if ($request->has('staff_user_id')) {
            $query->where('staff_user_id', $request->query('staff_user_id'));
        }
        if ($request->has('day_of_week')) {
            $query->where('day_of_week', (int) $request->query('day_of_week'));
        }

        $slots = $query->get()->map(function (TimetableSlot $slot): array {
            $staff = $slot->staff_user_id
                ? DB::connection('tenant')->table('users')->where('id', $slot->staff_user_id)->first()
                : null;

            return [
                'id' => $slot->id,
                'academic_year_id' => $slot->academic_year_id,
                'batch_id' => $slot->batch_id,
                'sub_batch_id' => $slot->sub_batch_id,
                'course_offering_id' => $slot->course_offering_id,
                'staff_user_id' => $slot->staff_user_id,
                'day_of_week' => $slot->day_of_week,
                'period_number' => $slot->period_number,
                'start_time' => $slot->start_time,
                'end_time' => $slot->end_time,
                'room' => $slot->room,
                'is_active' => $slot->is_active,
                'created_at' => $slot->created_at,
                'updated_at' => $slot->updated_at,
                'course_code' => $slot->courseOffering?->course?->code,
                'course_name' => $slot->courseOffering?->course?->name,
                'staff_name' => $staff?->name,
            ];
        });

        return response()->json([
            'data' => $slots,
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    public function store(Request $request, SaveTimetableSlotAction $action): JsonResponse
    {
        $validated = $request->validate([
            'academic_year_id' => ['required', 'string', Rule::exists('tenant.academic_years', 'id')],
            'batch_id' => ['required', 'string', Rule::exists('tenant.batches', 'id')],
            'sub_batch_id' => ['nullable', 'string', Rule::exists('tenant.sub_batches', 'id')],
            'course_offering_id' => ['required', 'string', Rule::exists('tenant.course_offerings', 'id')],
            'staff_user_id' => ['nullable', 'string', Rule::exists('tenant.users', 'id')],
            'day_of_week' => ['required', 'integer', 'min:1', 'max:7'],
            'period_number' => ['required', 'integer', 'min:1', 'max:12'],
            'start_time' => ['required', 'string'],
            'end_time' => ['required', 'string'],
            'room' => ['nullable', 'string', 'max:50'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $slot = $action->execute($validated);

        return response()->json([
            'data' => $slot,
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ], Response::HTTP_CREATED);
    }

    public function update(Request $request, string $id, SaveTimetableSlotAction $action): JsonResponse
    {
        $validated = $request->validate([
            'academic_year_id' => ['sometimes', 'string', Rule::exists('tenant.academic_years', 'id')],
            'batch_id' => ['sometimes', 'string', Rule::exists('tenant.batches', 'id')],
            'sub_batch_id' => ['nullable', 'string', Rule::exists('tenant.sub_batches', 'id')],
            'course_offering_id' => ['sometimes', 'string', Rule::exists('tenant.course_offerings', 'id')],
            'staff_user_id' => ['nullable', 'string', Rule::exists('tenant.users', 'id')],
            'day_of_week' => ['sometimes', 'integer', 'min:1', 'max:7'],
            'period_number' => ['sometimes', 'integer', 'min:1', 'max:12'],
            'start_time' => ['sometimes', 'string'],
            'end_time' => ['sometimes', 'string'],
            'room' => ['nullable', 'string', 'max:50'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $existing = TimetableSlot::findOrFail($id);
        $mergedData = array_merge($existing->toArray(), $validated);

        $slot = $action->execute($mergedData, $id);

        return response()->json([
            'data' => $slot,
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $slot = TimetableSlot::findOrFail($id);
        $slot->delete();

        return response()->json([
            'data' => null,
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }
}
