<?php

declare(strict_types=1);

namespace App\Modules\Leave\Actions;

use App\Modules\Leave\Models\StaffLeaveRequest;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

final class ProcessStaffLeaveApprovalAction
{
    public function execute(StaffLeaveRequest $leaveRequest, string $actorRole, string $actorUserId, string $decision, ?string $remarks): StaffLeaveRequest
    {
        if (! in_array($decision, ['approved', 'rejected'], true)) {
            throw ValidationException::withMessages(['decision' => ['Decision must be either approved or rejected.']]);
        }

        $now = Carbon::now();

        if ($leaveRequest->overall_status === 'pending_hod') {
            if ($actorRole !== 'hod') {
                throw ValidationException::withMessages(['actor' => ['Only HOD can act on pending_hod leave requests.']]);
            }

            if ($decision === 'rejected') {
                $leaveRequest->update([
                    'hod_status' => 'rejected',
                    'overall_status' => 'rejected',
                    'hod_user_id' => $actorUserId,
                    'hod_remarks' => $remarks,
                    'hod_acted_at' => $now,
                ]);
            } else {
                $nextStatus = ($leaveRequest->funding_stream === 'SF') ? 'pending_coordinator' : 'pending_principal';
                $leaveRequest->update([
                    'hod_status' => 'approved',
                    'overall_status' => $nextStatus,
                    'hod_user_id' => $actorUserId,
                    'hod_remarks' => $remarks,
                    'hod_acted_at' => $now,
                ]);
            }
        } elseif (in_array($leaveRequest->overall_status, ['pending_coordinator', 'pending_principal'], true)) {
            if ($actorRole !== $leaveRequest->final_approver_role) {
                throw ValidationException::withMessages(['actor' => ["Only {$leaveRequest->final_approver_role} can act on this stage."]]);
            }

            if ($leaveRequest->overall_status === 'pending_coordinator' && $actorRole !== 'coordinator') {
                throw ValidationException::withMessages(['actor' => ['Coordinator role required.']]);
            }

            if ($leaveRequest->overall_status === 'pending_principal' && $actorRole !== 'principal') {
                throw ValidationException::withMessages(['actor' => ['Principal role required.']]);
            }

            $leaveRequest->update([
                'final_status' => $decision,
                'overall_status' => $decision,
                'final_approver_user_id' => $actorUserId,
                'final_remarks' => $remarks,
                'final_acted_at' => $now,
            ]);
        } else {
            throw ValidationException::withMessages(['status' => ['Leave request is not in a pending review state.']]);
        }

        return $leaveRequest->fresh() ?? $leaveRequest;
    }
}
