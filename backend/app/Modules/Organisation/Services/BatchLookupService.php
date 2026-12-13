<?php

declare(strict_types=1);

namespace App\Modules\Organisation\Services;

use App\Modules\Organisation\Contracts\BatchLookupContract;
use App\Modules\Organisation\Models\Batch;

final class BatchLookupService implements BatchLookupContract
{
    public function findBatch(string $batchId): ?array
    {
        /** @var Batch|null $batch */
        $batch = Batch::query()
            ->with(['homeDepartment', 'academicYear'])
            ->find($batchId);

        if ($batch === null) {
            return null;
        }

        $startYear = (int) $batch->academicYear->start_date->format('Y');

        return [
            'id' => $batch->id,
            'department_id' => $batch->home_department_id,
            'department_code' => strtoupper($batch->homeDepartment->code),
            'department_scope_label' => $batch->homeDepartment->scope_label,
            'scope_label' => $batch->scope_label,
            'start_year' => $startYear,
            'current_semester' => (int) $batch->current_semester,
            'home_path' => $batch->home_path,
            'managing_path' => $batch->managing_path,
            'is_active' => $batch->status === 'active',
        ];
    }
}
