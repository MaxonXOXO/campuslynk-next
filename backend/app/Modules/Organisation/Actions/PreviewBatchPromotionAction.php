<?php

declare(strict_types=1);

namespace App\Modules\Organisation\Actions;

use App\Modules\Identity\Contracts\ScopeAssignmentLookupContract;
use App\Modules\Organisation\Models\Batch;
use App\Modules\Organisation\Models\Department;
use App\Modules\Organisation\Models\Institution;
use App\Modules\Organisation\Models\Program;
use App\Modules\Organisation\Services\GovernanceResolver;
use App\Modules\Organisation\Services\ScopePathBuilder;

final class PreviewBatchPromotionAction
{
    public function __construct(
        protected GovernanceResolver $governanceResolver,
        protected ScopePathBuilder $pathBuilder,
        protected ScopeAssignmentLookupContract $assignmentLookup
    ) {}

    /**
     * Compute the projected state transition for promoting a batch by one semester
     * without mutating any records.
     *
     * @return array{
     *     batch_id: string,
     *     batch_name: string,
     *     status: string,
     *     current_semester: int,
     *     next_semester: int|null,
     *     can_promote: bool,
     *     reason: string|null,
     *     current_managing_department: array{id: string, code: string, name: string, managing_path: string},
     *     projected_managing_department: array{id: string, code: string, name: string, managing_path: string}|null,
     *     governance_transfers: bool,
     *     sub_batches_count: int,
     *     assignments_to_archive: list<array{id: string, user_id: string, user_name: string, role_key: string}>
     * }
     */
    public function execute(Batch $batch): array
    {
        /** @var Department $currentManagingDept */
        $currentManagingDept = Department::findOrFail($batch->managing_department_id);

        $currentManagingDeptData = [
            'id' => $currentManagingDept->id,
            'code' => $currentManagingDept->code,
            'name' => $currentManagingDept->name,
            'managing_path' => $batch->managing_path,
        ];

        $canPromote = $batch->status === 'active' && $batch->current_semester < 6;
        $reason = null;

        if (! $canPromote) {
            $reason = $batch->status !== 'active'
                ? "Batch [{$batch->name}] has status [{$batch->status}]; only active batches can be promoted."
                : "Batch [{$batch->name}] is already in semester {$batch->current_semester} and cannot be promoted further.";

            return [
                'batch_id' => $batch->id,
                'batch_name' => $batch->name,
                'status' => $batch->status,
                'current_semester' => $batch->current_semester,
                'next_semester' => null,
                'can_promote' => false,
                'reason' => $reason,
                'current_managing_department' => $currentManagingDeptData,
                'projected_managing_department' => null,
                'governance_transfers' => false,
                'sub_batches_count' => $batch->subBatches()->count(),
                'assignments_to_archive' => [],
            ];
        }

        $nextSemester = $batch->current_semester + 1;
        $projectedManagingDeptId = $this->governanceResolver->resolve($batch->home_department_id, $nextSemester);

        /** @var Institution $institution */
        $institution = Institution::firstOrFail();

        /** @var Department $homeDept */
        $homeDept = Department::findOrFail($batch->home_department_id);

        /** @var Department $projectedManagingDept */
        $projectedManagingDept = Department::findOrFail($projectedManagingDeptId);

        /** @var Program $program */
        $program = Program::findOrFail($batch->program_id);

        $paths = $this->pathBuilder->buildBatchPaths(
            $institution,
            $homeDept,
            $projectedManagingDept,
            $program,
            $batch->scope_label
        );

        $projectedManagingDeptData = [
            'id' => $projectedManagingDept->id,
            'code' => $projectedManagingDept->code,
            'name' => $projectedManagingDept->name,
            'managing_path' => $paths['managing_path'],
        ];

        $assignmentsToArchive = [];
        if ($batch->current_semester <= 2 && $nextSemester >= 3) {
            $assignmentsToArchive = $this->assignmentLookup->findActiveAssignmentsForScope(
                $batch->scope_label,
                ['tutor', 'mentor']
            );
        }

        return [
            'batch_id' => $batch->id,
            'batch_name' => $batch->name,
            'status' => $batch->status,
            'current_semester' => $batch->current_semester,
            'next_semester' => $nextSemester,
            'can_promote' => true,
            'reason' => null,
            'current_managing_department' => $currentManagingDeptData,
            'projected_managing_department' => $projectedManagingDeptData,
            'governance_transfers' => $projectedManagingDept->id !== $currentManagingDept->id,
            'sub_batches_count' => $batch->subBatches()->count(),
            'assignments_to_archive' => $assignmentsToArchive,
        ];
    }
}

