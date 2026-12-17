<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Http\Controllers;

use App\Modules\Attendance\Models\SpecialAttendance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

class SpecialAttendanceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = SpecialAttendance::on('tenant');

        if ($request->has('batch_id')) {
            $query->where('batch_id', $request->query('batch_id'));
        }
        if ($request->has('student_id')) {
            $query->where('student_id', $request->query('student_id'));
        }
        if ($request->has('semester')) {
            $query->where('semester', $request->query('semester'));
        }

        $items = $query->orderBy('duty_date', 'desc')->paginate($request->integer('per_page', 15));

        return response()->json($items);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'student_id' => ['required', 'string', Rule::exists('tenant.students', 'id')],
            'batch_id' => ['required', 'string', Rule::exists('tenant.batches', 'id')],
            'semester' => ['required', 'integer', 'between:1,6'],
            'duty_date' => ['required', 'date'],
            'duty_type' => ['required', 'string', Rule::in(['official_duty', 'ncc_nss', 'sports', 'medical_grace', 'principal_special'])],
            'credited_hours' => ['required', 'integer', 'between:1,10'],
            'reason' => ['required', 'string', 'max:255'],
            'reference_no' => ['nullable', 'string', 'max:80'],
        ]);

        $user = $request->user();
        abort_if($user === null, 401);

        $special = SpecialAttendance::on('tenant')->create([
            ...$validated,
            'approved_by_user_id' => (string) $user->id,
            'status' => 'approved',
        ]);

        return response()->json(['message' => 'Special attendance recorded successfully', 'data' => $special], 201);
    }

    public function destroy(string $id): JsonResponse
    {
        $special = SpecialAttendance::on('tenant')->findOrFail($id);
        $special->update(['status' => 'revoked']);

        return response()->json(['message' => 'Special attendance revoked successfully', 'data' => $special]);
    }
}
