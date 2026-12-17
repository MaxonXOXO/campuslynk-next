<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Http\Controllers;

use App\Modules\Assessment\Actions\CalculateCourseCiaAction;
use App\Modules\Assessment\Actions\UpdateCiaApprovalAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CiaController
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $query = DB::connection('tenant')
            ->table('cia_summaries')
            ->join('course_offerings', 'course_offerings.id', '=', 'cia_summaries.course_offering_id')
            ->select(
                'cia_summaries.*',
                'course_offerings.batch_id',
                'course_offerings.semester'
            );

        if ($request->has('course_offering_id')) {
            $query->where('cia_summaries.course_offering_id', $request->input('course_offering_id'));
        }

        if ($request->has('batch_id')) {
            $query->where('course_offerings.batch_id', $request->input('batch_id'));
        }

        if ($request->has('semester')) {
            $query->where('course_offerings.semester', (int) $request->input('semester'));
        }

        $summaries = $query->get();

        $approval = null;
        if ($request->has('batch_id') && $request->has('semester')) {
            $approval = DB::connection('tenant')
                ->table('consolidated_cia_approvals')
                ->where('batch_id', $request->input('batch_id'))
                ->where('semester', (int) $request->input('semester'))
                ->first();
        }

        $approvalStatus = $approval !== null ? (string) $approval->status : 'draft';
        $approvalRemarks = $approval?->remarks;

        $result = $summaries->map(function (object $summary) use ($approvalStatus, $approvalRemarks): object {
            $summary->approval_status = $approvalStatus;
            $summary->approval_remarks = $approvalRemarks;

            return $summary;
        });

        return response()->json([
            'data' => $result,
        ]);
    }

    public function calculate(Request $request, CalculateCourseCiaAction $action): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $validated = $request->validate([
            'course_offering_id' => ['required', 'string', 'exists:tenant.course_offerings,id'],
        ]);

        $summaries = $action->execute((string) $validated['course_offering_id']);

        return response()->json([
            'message' => 'CIA calculation completed successfully.',
            'data' => $summaries,
        ]);
    }

    public function approval(Request $request, UpdateCiaApprovalAction $action): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $validated = $request->validate([
            'batch_id' => ['required', 'string', 'exists:tenant.batches,id'],
            'semester' => ['required', 'integer', 'min:1', 'max:6'],
            'action' => ['required', 'string', 'in:submit,lock,unlock'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        $approval = $action->execute(
            batchId: (string) $validated['batch_id'],
            semester: (int) $validated['semester'],
            action: (string) $validated['action'],
            actorUserId: (string) $user->id,
            remarks: isset($validated['remarks']) ? (string) $validated['remarks'] : null,
        );

        return response()->json([
            'message' => 'CIA approval status updated successfully to '.$approval->status,
            'data' => $approval,
        ]);
    }
}
