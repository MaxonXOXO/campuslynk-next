<?php

declare(strict_types=1);

namespace App\Modules\Academics\Services;

use App\Modules\Academics\Contracts\AcademicsDirectoryContract;
use App\Modules\Academics\Models\CourseOffering;
use App\Modules\Academics\Models\TimetableSlot;

class AcademicsDirectoryService implements AcademicsDirectoryContract
{
    public function listOfferingsForBatch(string $batchId, ?int $semester = null): array
    {
        $query = CourseOffering::query()
            ->with(['course'])
            ->where('batch_id', $batchId);

        if ($semester !== null) {
            $query->where('semester', $semester);
        }

        return $query->get()->toArray();
    }

    public function findOffering(string $offeringId): ?array
    {
        $offering = CourseOffering::query()
            ->with(['course', 'assignments'])
            ->find($offeringId);

        return $offering?->toArray();
    }

    public function listTimetableForBatch(string $batchId): array
    {
        return TimetableSlot::query()
            ->with(['courseOffering.course'])
            ->where('batch_id', $batchId)
            ->whereRaw('is_active is true')
            ->orderBy('day_of_week')
            ->orderBy('period_number')
            ->get()
            ->toArray();
    }
}
