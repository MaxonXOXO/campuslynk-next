<?php

declare(strict_types=1);

namespace App\Modules\Organisation\Contracts;

interface BatchLookupContract
{
    /**
     * Look up an academic batch and its current home/managing scope paths.
     *
     * @return array{
     *     id: string,
     *     department_id: string,
     *     department_code: string,
     *     department_scope_label: string,
     *     scope_label: string,
     *     start_year: int,
     *     current_semester: int,
     *     home_path: string,
     *     managing_path: string,
     *     is_active: bool
     * }|null
     */
    public function findBatch(string $batchId): ?array;
}
