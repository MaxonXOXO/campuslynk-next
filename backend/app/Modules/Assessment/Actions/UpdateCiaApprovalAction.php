<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Actions;

use App\Modules\Assessment\Models\ConsolidatedCiaApproval;
use Illuminate\Support\Carbon;

final class UpdateCiaApprovalAction
{
    public function execute(
        string $batchId,
        int $semester,
        string $action,
        string $actorUserId,
        ?string $remarks = null,
    ): ConsolidatedCiaApproval {
        $statusMap = [
            'submit' => 'submitted',
            'lock' => 'locked',
            'unlock' => 'draft',
        ];

        $newStatus = $statusMap[$action] ?? 'draft';
        $now = Carbon::now();

        $attributes = [
            'status' => $newStatus,
            'remarks' => $remarks,
        ];

        if ($action === 'submit') {
            $attributes['submitted_by_user_id'] = $actorUserId;
            $attributes['submitted_at'] = $now;
        } elseif ($action === 'lock') {
            $attributes['approved_by_user_id'] = $actorUserId;
            $attributes['approved_at'] = $now;
        } elseif ($action === 'unlock') {
            $attributes['approved_by_user_id'] = null;
            $attributes['approved_at'] = null;
        }

        /** @var ConsolidatedCiaApproval $approval */
        $approval = ConsolidatedCiaApproval::updateOrCreate(
            [
                'batch_id' => $batchId,
                'semester' => $semester,
            ],
            $attributes
        );

        return $approval;
    }
}
