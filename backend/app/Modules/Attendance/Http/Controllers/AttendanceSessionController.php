<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Http\Controllers;

use App\Modules\Attendance\Actions\MarkAttendanceSessionAction;
use App\Modules\Attendance\Models\AttendanceSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

class AttendanceSessionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = AttendanceSession::on('tenant')->with(['records']);

        if ($request->has('batch_id')) {
            $query->where('batch_id', $request->query('batch_id'));
        }
        if ($request->has('course_offering_id')) {
            $query->where('course_offering_id', $request->query('course_offering_id'));
        }
        if ($request->has('session_date')) {
            $query->where('session_date', $request->query('session_date'));
        }

        $sessions = $query->orderBy('session_date', 'desc')->paginate($request->integer('per_page', 15));

        return response()->json($sessions);
    }

    public function store(Request $request, MarkAttendanceSessionAction $action): JsonResponse
    {
        $validated = $request->validate([
            'session_id' => ['nullable', 'string', Rule::exists('tenant.attendance_sessions', 'id')],
            'course_offering_id' => ['required_without:session_id', 'string', Rule::exists('tenant.course_offerings', 'id')],
            'batch_id' => ['required_without:session_id', 'string', Rule::exists('tenant.batches', 'id')],
            'sub_batch_id' => ['nullable', 'string', Rule::exists('tenant.sub_batches', 'id')],
            'session_date' => ['required_without:session_id', 'date'],
            'period_number' => ['required_without:session_id', 'integer', 'between:1,10'],
            'topics_covered' => ['nullable', 'string'],
            'records' => ['required', 'array'],
            'records.*.student_id' => ['required', 'string', Rule::exists('tenant.students', 'id')],
            'records.*.status' => ['required', 'string', Rule::in(['present', 'absent', 'duty_leave'])],
            'records.*.remarks' => ['nullable', 'string', 'max:255'],
        ]);

        $user = $request->user();
        abort_if($user === null, 401);

        $session = $action->execute($validated, (string) $user->id);

        return response()->json(['message' => 'Attendance saved successfully', 'data' => $session], 201);
    }

    public function show(string $id): JsonResponse
    {
        $session = AttendanceSession::on('tenant')->with(['records'])->findOrFail($id);

        return response()->json($session);
    }

    public function lock(string $id): JsonResponse
    {
        $session = AttendanceSession::on('tenant')->findOrFail($id);
        $session->update(['status' => 'locked']);

        return response()->json(['message' => 'Attendance session locked successfully', 'data' => $session]);
    }
}
