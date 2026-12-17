<?php

declare(strict_types=1);

namespace App\Modules\Leave\Http\Controllers;

use App\Modules\Leave\Models\StudentLeaveRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;

class StudentLeaveController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = StudentLeaveRequest::query();

        if ($request->has('batch_id')) {
            $query->where('batch_id', $request->input('batch_id'));
        }

        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        return response()->json([
            'success' => true,
            'data' => $query->latest()->paginate($request->integer('per_page', 15)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'student_id' => ['required', 'string', 'exists:tenant.students,id'],
            'batch_id' => ['required', 'string', 'exists:tenant.batches,id'],
            'from_date' => ['required', 'date'],
            'to_date' => ['required', 'date', 'after_or_equal:from_date'],
            'reason' => ['required', 'string'],
        ]);

        $leave = StudentLeaveRequest::create([
            ...$validated,
            'status' => 'pending',
        ]);

        return response()->json([
            'success' => true,
            'data' => $leave,
        ], 201);
    }

    public function review(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:approved,rejected'],
            'reviewer_remarks' => ['nullable', 'string'],
        ]);

        $user = $request->user();
        abort_if($user === null, 401);

        /** @var StudentLeaveRequest $leave */
        $leave = StudentLeaveRequest::findOrFail($id);

        $leave->update([
            'status' => $validated['status'],
            'reviewed_by_user_id' => (string) $user->id,
            'reviewer_remarks' => $validated['reviewer_remarks'] ?? null,
            'reviewed_at' => Carbon::now(),
        ]);

        return response()->json([
            'success' => true,
            'data' => $leave,
        ]);
    }
}
