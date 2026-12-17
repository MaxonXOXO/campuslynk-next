<?php

declare(strict_types=1);

namespace App\Modules\Organisation\Contracts;

interface BatchStudentCountContract
{
    /**
     * Count active students grouped by batch ID for the given batch IDs.
     *
     * @param  list<string>  $batchIds
     * @return array<string, int>
     */
    public function countActiveByBatchIds(array $batchIds): array;
}
