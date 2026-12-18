<?php

declare(strict_types=1);

namespace App\Modules\Leave\Http\Controllers;

use App\Modules\Leave\Actions\ProcessStaffLeaveApprovalAction;
use App\Modules\Leave\Models\StaffLeaveRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StaffLeaveController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = StaffLeaveRequest::query();

        if ($request->has('department_id')) {
            $query->where('department_id', $request->input('department_id'));
        }

        if ($request->has('overall_status')) {
            $query->where('overall_status', $request->input('overall_status'));
        }

        if ($request->has('staff_user_id')) {
            $query->where('staff_user_id', $request->input('staff_user_id'));
        }

        return response()->json([
            'success' => true,
            'data' => $query->latest()->paginate($request->integer('per_page', 15)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'department_id' => ['required', 'string', 'exists:tenant.departments,id'],
            'leave_type' => ['required', 'string', 'in:cl,ccl,duty,medical,special,lop'],
            'from_date' => ['required', 'date'],
            'to_date' => ['required', 'date', 'after_or_equal:from_date'],
            'session_type' => ['nullable', 'string', 'in:full_day,fn,an'],
            'total_days' => ['required', 'numeric', 'min:0.5'],
            'reason' => ['required', 'string'],
            'work_arrangement' => ['nullable', 'array'],
        ]);

        $user = $request->user();
        abort_if($user === null, 401);

        $department = DB::connection('tenant')->table('departments')
            ->leftJoin('streams', 'departments.stream_id', '=', 'streams.id')
            ->where('departments.id', $validated['department_id'])
            ->select('streams.code as stream_code')
            ->first();
        $rawStream = $department !== null && isset($department->stream_code)
            ? strtoupper((string) $department->stream_code)
            : 'AIDED';
        $fundingStream = in_array($rawStream, ['AIDED', 'SF', 'SHARED'], true) ? $rawStream : 'AIDED';
        $finalApproverRole = ($fundingStream === 'SF') ? 'coordinator' : 'principal';

        $leaveCode = 'SLV-'.date('Y').'-'.strtoupper(Str::random(6));

        $leave = StaffLeaveRequest::create([
            ...$validated,
            'leave_code' => $leaveCode,
            'staff_user_id' => (string) $user->id,
            'funding_stream' => $fundingStream,
            'session_type' => $validated['session_type'] ?? 'full_day',
            'final_approver_role' => $finalApproverRole,
            'overall_status' => 'pending_hod',
            'hod_status' => 'pending',
            'final_status' => 'pending',
        ]);

        return response()->json([
            'success' => true,
            'data' => $leave,
        ], 201);
    }

    public function approve(Request $request, string $id, ProcessStaffLeaveApprovalAction $action): JsonResponse
    {
        $validated = $request->validate([
            'actor_role' => ['required', 'string', 'in:hod,coordinator,principal'],
            'decision' => ['required', 'string', 'in:approved,rejected'],
            'remarks' => ['nullable', 'string'],
        ]);

        $user = $request->user();
        abort_if($user === null, 401);

        /** @var StaffLeaveRequest $leave */
        $leave = StaffLeaveRequest::findOrFail($id);

        $updated = $action->execute(
            leaveRequest: $leave,
            actorRole: $validated['actor_role'],
            actorUserId: (string) $user->id,
            decision: $validated['decision'],
            remarks: $validated['remarks'] ?? null
        );

        return response()->json([
            'success' => true,
            'data' => $updated,
        ]);
    }
}
