<?php

declare(strict_types=1);

namespace App\Modules\Organisation\Actions;

use App\Core\Audit\ScopedActivity;
use App\Modules\Organisation\Events\GovernanceRuleUpdated;
use App\Modules\Organisation\Exceptions\GovernanceRuleOverlapException;
use App\Modules\Organisation\Models\DepartmentSemesterGovernance;
use App\Modules\Organisation\Services\GovernanceBatchRecomputer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class UpdateGovernanceRuleAction
{
    public function __construct(
        protected GovernanceBatchRecomputer $recomputer
    ) {}

    public function execute(
        DepartmentSemesterGovernance $rule,
        string $managingDepartmentId,
        ?int $semesterFrom = null,
        ?int $semesterTo = null,
        ?Authenticatable $actor = null
    ): DepartmentSemesterGovernance {
        try {
            DB::connection('tenant')->transaction(function () use (
                $rule,
                $managingDepartmentId,
                $semesterFrom,
                $semesterTo,
                $actor
            ): void {
                $rule->managing_department_id = $managingDepartmentId;
                if ($semesterFrom !== null) {
                    $rule->semester_from = $semesterFrom;
                }
                if ($semesterTo !== null) {
                    $rule->semester_to = $semesterTo;
                }
                $rule->save();

                // Recompute every active batch of this home department through GovernanceResolver
                // so cohorts entering OR leaving an edited semester range stay consistent.
                $this->recomputer->recomputeForHomeDepartment($rule->home_department_id);

                if ($actor instanceof Model) {
                    ScopedActivity::log('organisation')
                        ->performedOn($rule)
                        ->causedBy($actor)
                        ->log("Updated department semester governance rule [{$rule->id}].");
                }
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23P01' || str_contains($e->getMessage(), 'dept_sem_gov_no_overlap')) {
                throw new GovernanceRuleOverlapException(
                    'A governance rule already covers one or more semesters in this range for the selected home department.',
                    previous: $e
                );
            }

            throw $e;
        }

        GovernanceRuleUpdated::dispatch($rule);

        return $rule;
    }
}
