<?php

declare(strict_types=1);

namespace App\Modules\Students\Services;

use App\Modules\Organisation\Contracts\BatchStudentCountContract;
use App\Modules\Students\Models\BatchEnrollment;

final class BatchStudentCountService implements BatchStudentCountContract
{
    /**
     * Count active student enrollments grouped by batch ID in one query.
     *
     * @param  list<string>  $batchIds
     * @return array<string, int>
     */
    public function countActiveByBatchIds(array $batchIds): array
    {
        $uniqueIds = array_values(array_unique(array_filter(
            $batchIds,
            static fn (string $id): bool => $id !== ''
        )));

        if ($uniqueIds === []) {
            return [];
        }

        /** @var array<string, int|string> $rows */
        $rows = BatchEnrollment::query()
            ->selectRaw('batch_id, COUNT(*)::int AS aggregate_count')
            ->whereIn('batch_id', $uniqueIds)
            ->whereRaw('is_active is true')
            ->whereNull('ended_at')
            ->groupBy('batch_id')
            ->pluck('aggregate_count', 'batch_id')
            ->all();

        $counts = [];
        foreach ($rows as $batchId => $count) {
            $counts[(string) $batchId] = (int) $count;
        }

        return $counts;
    }
}
