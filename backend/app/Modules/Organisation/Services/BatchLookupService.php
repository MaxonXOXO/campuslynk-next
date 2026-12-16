<?php

declare(strict_types=1);

namespace App\Modules\Organisation\Services;

use App\Modules\Organisation\Contracts\BatchLookupContract;
use App\Modules\Organisation\Models\Batch;
use App\Modules\Organisation\Models\Department;

final class BatchLookupService implements BatchLookupContract
{
    public function findBatch(string $batchId): ?array
    {
        /** @var Batch|null $batch */
        $batch = Batch::query()
            ->with(['homeDepartment', 'managingDepartment', 'academicYear'])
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
            'managing_department_scope_label' => $batch->managingDepartment->scope_label,
            'scope_label' => $batch->scope_label,
            'start_year' => $startYear,
            'current_semester' => (int) $batch->current_semester,
            'home_path' => $batch->home_path,
            'managing_path' => $batch->managing_path,
            'is_active' => $batch->status === 'active',
        ];
    }

    public function listDepartmentCodes(): array
    {
        return array_values(
            Department::query()
                ->orderBy('code')
                ->pluck('code')
                ->map(static fn (string $code): string => strtoupper(trim($code)))
                ->unique()
                ->all()
        );
    }

    public function findBatchesByDepartmentAndStartYear(string $departmentCode, int $startYear): array
    {
        $normalisedCode = strtoupper(trim($departmentCode));

        return array_values(
            Batch::query()
                ->with(['homeDepartment', 'academicYear'])
                ->where('status', 'active')
                ->whereHas('homeDepartment', static function ($query) use ($normalisedCode): void {
                    $query->whereRaw('UPPER(code) = ?', [$normalisedCode]);
                })
                ->whereHas('academicYear', static function ($query) use ($startYear): void {
                    $query->whereYear('start_date', $startYear);
                })
                ->orderBy('id')
                ->get()
                ->map(static fn (Batch $batch): array => [
                    'id' => $batch->id,
                    'department_id' => $batch->home_department_id,
                    'department_code' => strtoupper($batch->homeDepartment->code),
                    'start_year' => (int) $batch->academicYear->start_date->format('Y'),
                    'current_semester' => (int) $batch->current_semester,
                ])
                ->all()
        );
    }
}
