<?php

declare(strict_types=1);

namespace App\Modules\Academics\Actions;

use App\Modules\Academics\Models\TimetableSlot;
use Illuminate\Validation\ValidationException;

final class SaveTimetableSlotAction
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(array $data, ?string $slotId = null): TimetableSlot
    {
        $existing = $slotId !== null ? TimetableSlot::findOrFail($slotId) : null;

        $academicYearId = (string) ($data['academic_year_id'] ?? ($existing !== null ? $existing->academic_year_id : ''));
        $batchId = (string) ($data['batch_id'] ?? ($existing !== null ? $existing->batch_id : ''));
        $subBatchId = array_key_exists('sub_batch_id', $data)
            ? ($data['sub_batch_id'] !== null ? (string) $data['sub_batch_id'] : null)
            : $existing?->sub_batch_id;
        $staffUserId = array_key_exists('staff_user_id', $data)
            ? ($data['staff_user_id'] !== null ? (string) $data['staff_user_id'] : null)
            : $existing?->staff_user_id;
        $dayOfWeek = (int) ($data['day_of_week'] ?? ($existing !== null ? $existing->day_of_week : 1));
        $periodNumber = (int) ($data['period_number'] ?? ($existing !== null ? $existing->period_number : 1));
        $isActive = (bool) ($data['is_active'] ?? ($existing !== null ? $existing->is_active : true));

        if ($isActive) {
            // Check conflicts in timetable_slots
            // for the same academic_year_id, day_of_week, period_number, is_active = true, excluding $slotId
            $query = TimetableSlot::where('academic_year_id', $academicYearId)
                ->where('day_of_week', $dayOfWeek)
                ->where('period_number', $periodNumber)
                ->whereRaw('is_active is true');

            if ($slotId !== null) {
                $query->where('id', '!=', $slotId);
            }

            // Clone query for batch conflict check
            // Batch conflict: same batch_id AND (sub_batch_id is null on either existing or incoming, OR same sub_batch_id)
            $batchConflictQuery = (clone $query)->where('batch_id', $batchId)
                ->where(function ($q) use ($subBatchId): void {
                    if ($subBatchId === null) {
                        $q->whereNull('sub_batch_id')
                            ->orWhereNotNull('sub_batch_id');
                    } else {
                        $q->whereNull('sub_batch_id')
                            ->orWhere('sub_batch_id', $subBatchId);
                    }
                });

            if ($batchConflictQuery->exists()) {
                throw ValidationException::withMessages([
                    'batch_id' => ['A timetable slot already exists for this batch/sub-batch at the specified day and period.'],
                ]);
            }

            // Staff conflict: if staff_user_id is non-null, same staff_user_id across any batch
            if ($staffUserId !== null && $staffUserId !== '') {
                $staffConflictQuery = (clone $query)->where('staff_user_id', $staffUserId);
                if ($staffConflictQuery->exists()) {
                    throw ValidationException::withMessages([
                        'staff_user_id' => ['The staff member is already assigned to another timetable slot at the specified day and period.'],
                    ]);
                }
            }
        }

        if ($existing !== null) {
            $existing->update($data);

            return $existing;
        }

        return TimetableSlot::create($data);
    }
}
