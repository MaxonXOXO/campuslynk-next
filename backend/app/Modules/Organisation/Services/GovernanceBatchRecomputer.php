<?php

declare(strict_types=1);

namespace App\Modules\Organisation\Services;

use App\Modules\Organisation\Models\Batch;
use App\Modules\Organisation\Models\Department;
use App\Modules\Organisation\Models\DepartmentSemesterGovernance;
use App\Modules\Organisation\Models\Institution;
use App\Modules\Organisation\Models\Program;
use App\Modules\Organisation\Models\SubBatch;

class GovernanceBatchRecomputer
{
    public function __construct(
        protected GovernanceResolver $governanceResolver,
        protected ScopePathBuilder $pathBuilder
    ) {}

    /**
     * Recompute managing_department_id and ltree paths for ALL active batches
     * (and their child sub-batches) belonging to the given home department.
     */
    public function recomputeForHomeDepartment(string $homeDepartmentId): void
    {
        $batches = DepartmentSemesterGovernance::activeBatchesForHomeDepartmentsQuery([$homeDepartmentId])
            ->with('subBatches')
            ->get();

        if ($batches->isEmpty()) {
            return;
        }

        /** @var Institution $institution */
        $institution = Institution::firstOrFail();

        /** @var Department $homeDept */
        $homeDept = Department::findOrFail($homeDepartmentId);

        /** @var array<string, Department> $departmentsCache */
        $departmentsCache = [$homeDept->id => $homeDept];

        /** @var array<string, Program> $programsCache */
        $programsCache = [];

        /** @var Batch $batch */
        foreach ($batches as $batch) {
            $resolvedManagingDeptId = $this->governanceResolver->resolve(
                $homeDepartmentId,
                $batch->current_semester
            );

            if (! isset($departmentsCache[$resolvedManagingDeptId])) {
                /** @var Department $resolvedDept */
                $resolvedDept = Department::findOrFail($resolvedManagingDeptId);
                $departmentsCache[$resolvedManagingDeptId] = $resolvedDept;
            }
            $managingDept = $departmentsCache[$resolvedManagingDeptId];

            if (! isset($programsCache[$batch->program_id])) {
                /** @var Program $resolvedProg */
                $resolvedProg = Program::findOrFail($batch->program_id);
                $programsCache[$batch->program_id] = $resolvedProg;
            }
            $program = $programsCache[$batch->program_id];

            $paths = $this->pathBuilder->buildBatchPaths(
                $institution,
                $homeDept,
                $managingDept,
                $program,
                $batch->scope_label
            );

            $batch->managing_department_id = $resolvedManagingDeptId;
            $batch->home_path = $paths['home_path'];
            $batch->managing_path = $paths['managing_path'];

            if ($batch->isDirty(['managing_department_id', 'home_path', 'managing_path'])) {
                $batch->save();
            }

            /** @var SubBatch $subBatch */
            foreach ($batch->subBatches as $subBatch) {
                $subPaths = $this->pathBuilder->buildSubBatchPaths($batch, $subBatch->scope_label);
                $subBatch->home_path = $subPaths['home_path'];
                $subBatch->managing_path = $subPaths['managing_path'];

                if ($subBatch->isDirty(['home_path', 'managing_path'])) {
                    $subBatch->save();
                }
            }
        }
    }
}

