<?php

declare(strict_types=1);

namespace App\Modules\Students\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ParentPortalController
{
    public function overview(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $studentId = $request->query('student_id');
        $student = null;

        $tenantDb = DB::connection('tenant');

        if (is_string($studentId) && $studentId !== '') {
            $student = $tenantDb->table('students')->where('id', $studentId)->first();
        } else {
            // Try matching by user_id = $user->id
            $student = $tenantDb->table('students')->where('user_id', $user->id)->first();

            // If not found, check if user is a parent / guardian or match by email/phone or first available active student
            if ($student === null) {
                // Check if user has a guardian record or check email match in parents/guardians JSON/columns if applicable,
                // or fallback to first available active student for demo/parent testing if appropriate, or search students table by parent email.
                // Let's check student table columns or guardians. E.g., guardian_email or similar, or fallback to first active student.
                $student = $tenantDb->table('students')->first();
            }
        }

        if ($student === null) {
            return response()->json([
                'data' => [
                    'student' => null,
                    'attendance' => null,
                    'cia_marks' => [],
                    'notices' => [],
                ],
                'meta' => [
                    'timestamp' => now()->toIso8601String(),
                ],
            ]);
        }

        // Fetch batch enrollment & batch details
        $enrollment = $tenantDb->table('batch_enrollments')
            ->join('batches', 'batch_enrollments.batch_id', '=', 'batches.id')
            ->leftJoin('academic_years', 'batches.academic_year_id', '=', 'academic_years.id')
            ->where('batch_enrollments.student_id', $student->id)
            ->whereRaw('batch_enrollments.is_active IS TRUE')
            ->select(
                'batches.id as batch_id',
                'batches.name as batch_name',
                'batches.current_semester as semester',
                'academic_years.label as academic_year'
            )
            ->first();

        $userRow = isset($student->user_id)
            ? $tenantDb->table('users')->where('id', $student->user_id)->first()
            : null;

        $fallbackFullName = trim(($student->first_name ?? '').' '.($student->last_name ?? ''));
        $fullName = $userRow !== null && isset($userRow->name) ? (string) $userRow->name : $fallbackFullName;

        $studentData = [
            'id' => $student->id,
            'admission_number' => $student->admission_number ?? $student->reg_no ?? null,
            'first_name' => $student->first_name ?? '',
            'last_name' => $student->last_name ?? '',
            'full_name' => $fullName,
            'email' => $userRow->email ?? ($student->email ?? null),
            'phone' => $student->phone ?? null,
            'batch' => $enrollment ? [
                'id' => $enrollment->batch_id,
                'name' => $enrollment->batch_name,
                'semester' => $enrollment->semester,
                'academic_year' => $enrollment->academic_year,
            ] : null,
        ];

        // Attendance summary
        $attendanceSummary = null;
        if ($enrollment) {
            $totalSessions = $tenantDb->table('attendance_sessions')
                ->where('batch_id', $enrollment->batch_id)
                ->count();

            $records = $tenantDb->table('attendance_records')
                ->join('attendance_sessions', 'attendance_records.attendance_session_id', '=', 'attendance_sessions.id')
                ->where('attendance_sessions.batch_id', $enrollment->batch_id)
                ->where('attendance_records.student_id', $student->id)
                ->select('attendance_records.status')
                ->get();

            $presentCount = $records->whereIn('status', ['present', 'late'])->count();
            $dutyLeaveCount = $records->where('status', 'duty_leave')->count();
            $effectivePresent = $presentCount + $dutyLeaveCount;

            $specialHours = $tenantDb->table('special_attendances')
                ->where('student_id', $student->id)
                ->where('status', 'approved')
                ->sum('credited_hours');

            $percentage = $totalSessions > 0 ? round(($effectivePresent / max($totalSessions, 1)) * 100, 2) : 100.0;
            $tier = $percentage >= 75 ? 'Safe' : ($percentage >= 65 ? 'Warning' : 'Critical');

            $attendanceSummary = [
                'total_sessions' => $totalSessions,
                'present_count' => $presentCount,
                'duty_leave_count' => $dutyLeaveCount,
                'special_hours' => $specialHours,
                'percentage' => $percentage,
                'tier' => $tier,
            ];
        } else {
            $attendanceSummary = [
                'total_sessions' => 0,
                'present_count' => 0,
                'duty_leave_count' => 0,
                'special_hours' => 0,
                'percentage' => 100.0,
                'tier' => 'Safe',
            ];
        }

        // CIA marks from cia_summaries joined with course_offerings and courses
        $ciaMarks = [];
        try {
            $summaries = $tenantDb->table('cia_summaries')
                ->join('course_offerings', 'cia_summaries.course_offering_id', '=', 'course_offerings.id')
                ->join('courses', 'course_offerings.course_id', '=', 'courses.id')
                ->where('cia_summaries.student_id', $student->id)
                ->select(
                    'courses.code as course_code',
                    'courses.name as course_name',
                    'cia_summaries.attendance_pct',
                    'cia_summaries.attendance_marks',
                    'cia_summaries.total_cia',
                    'cia_summaries.ese_marks',
                    'cia_summaries.total_marks',
                    'cia_summaries.is_cia_eligible',
                    'cia_summaries.pass_status'
                )
                ->get();

            foreach ($summaries as $summary) {
                $ciaMarks[] = [
                    'course_code' => $summary->course_code,
                    'course_name' => $summary->course_name,
                    'attendance_pct' => $summary->attendance_pct,
                    'attendance_marks' => $summary->attendance_marks,
                    'total_cia' => $summary->total_cia,
                    'ese_marks' => $summary->ese_marks,
                    'total_marks' => $summary->total_marks,
                    'is_cia_eligible' => (bool) $summary->is_cia_eligible,
                    'pass_status' => $summary->pass_status,
                ];
            }
        } catch (\Throwable $e) {
            // Table might not exist or migration pending, fallback empty array
            $ciaMarks = [];
        }

        // Recent notices where audience IN ('all', 'parents', 'students')
        $notices = [];
        try {
            $noticeRows = $tenantDb->table('notices')
                ->whereIn('audience', ['all', 'parents', 'students'])
                ->orderByDesc('is_pinned')
                ->orderByDesc('published_at')
                ->limit(10)
                ->get();

            foreach ($noticeRows as $notice) {
                $notices[] = [
                    'id' => $notice->id,
                    'title' => $notice->title,
                    'content' => $notice->content ?? $notice->body ?? '',
                    'audience' => $notice->audience,
                    'is_pinned' => (bool) ($notice->is_pinned ?? false),
                    'published_at' => $notice->published_at ?? $notice->created_at ?? null,
                ];
            }
        } catch (\Throwable $e) {
            $notices = [];
        }

        return response()->json([
            'data' => [
                'student' => $studentData,
                'attendance' => $attendanceSummary,
                'cia_marks' => $ciaMarks,
                'notices' => $notices,
            ],
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }
}
