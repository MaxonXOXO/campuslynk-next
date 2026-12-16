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
     *     managing_department_scope_label: string,
     *     scope_label: string,
     *     start_year: int,
     *     current_semester: int,
     *     home_path: string,
     *     managing_path: string,
     *     is_active: bool
     * }|null
     */
    public function findBatch(string $batchId): ?array;

    /**
     * List all uppercase department codes in the active tenant.
     *
     * @return list<string>
     */
    public function listDepartmentCodes(): array;

    /**
     * Find active batches matching a department code and academic-year start year.
     *
     * @return list<array{
     *     id: string,
     *     department_id: string,
     *     department_code: string,
     *     start_year: int,
     *     current_semester: int
     * }>
     */
    public function findBatchesByDepartmentAndStartYear(string $departmentCode, int $startYear): array;
}
