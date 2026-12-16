<?php

declare(strict_types=1);

namespace App\Modules\Organisation\Actions;

use App\Core\Audit\ScopedActivity;
use App\Modules\Organisation\Events\GovernanceRuleUpdated;
use App\Modules\Organisation\Models\DepartmentSemesterGovernance;
use App\Modules\Organisation\Services\GovernanceBatchRecomputer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class DeleteGovernanceRuleAction
{
    public function __construct(
        protected GovernanceBatchRecomputer $recomputer
    ) {}

    public function execute(
        DepartmentSemesterGovernance $rule,
        ?Authenticatable $actor = null
    ): void {
        $homeDepartmentId = $rule->home_department_id;

        DB::connection('tenant')->transaction(function () use ($rule, $homeDepartmentId, $actor): void {
            if ($actor instanceof Model) {
                ScopedActivity::log('organisation')
                    ->performedOn($rule)
                    ->causedBy($actor)
                    ->log("Deleted department semester governance rule [{$rule->id}].");
            }

            $rule->delete();

            $this->recomputer->recomputeForHomeDepartment($homeDepartmentId);
        });

        GovernanceRuleUpdated::dispatch($rule);
    }
}
