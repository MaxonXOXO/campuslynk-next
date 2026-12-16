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

final class CreateGovernanceRuleAction
{
    public function __construct(
        protected GovernanceBatchRecomputer $recomputer
    ) {}

    public function execute(
        string $homeDepartmentId,
        int $semesterFrom,
        int $semesterTo,
        string $managingDepartmentId,
        ?Authenticatable $actor = null
    ): DepartmentSemesterGovernance {
        try {
            /** @var DepartmentSemesterGovernance $rule */
            $rule = DB::connection('tenant')->transaction(function () use (
                $homeDepartmentId,
                $semesterFrom,
                $semesterTo,
                $managingDepartmentId,
                $actor
            ): DepartmentSemesterGovernance {
                /** @var DepartmentSemesterGovernance $created */
                $created = DepartmentSemesterGovernance::create([
                    'home_department_id' => $homeDepartmentId,
                    'semester_from' => $semesterFrom,
                    'semester_to' => $semesterTo,
                    'managing_department_id' => $managingDepartmentId,
                ]);

                $this->recomputer->recomputeForHomeDepartment($homeDepartmentId);

                if ($actor instanceof Model) {
                    ScopedActivity::log('organisation')
                        ->performedOn($created)
                        ->causedBy($actor)
                        ->log("Created department semester governance rule [{$created->id}].");
                }

                return $created;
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
