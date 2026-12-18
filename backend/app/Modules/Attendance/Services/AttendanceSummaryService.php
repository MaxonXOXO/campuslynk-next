<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Services;

use App\Modules\Attendance\Contracts\AttendanceSummaryContract;
use Illuminate\Support\Facades\DB;

final class AttendanceSummaryService implements AttendanceSummaryContract
{
    /**
     * @return array<string, mixed>
     */
    public function getBatchSummary(string $batchId, ?int $semester = null, string $regulationCode = 'REV2026'): array
    {
        $connection = DB::connection('tenant');

        $students = $connection->table('students')
            ->join('batch_enrollments', 'students.id', '=', 'batch_enrollments.student_id')
            ->leftJoin('users', 'students.user_id', '=', 'users.id')
            ->where('batch_enrollments.batch_id', $batchId)
            ->whereRaw('batch_enrollments.is_active IS TRUE')
            ->select(
                'students.id',
                'batch_enrollments.roll_number as roll_no',
                'users.name as full_name'
            )
            ->orderBy('batch_enrollments.roll_number')
            ->get();

        $totalSessions = $connection->table('attendance_sessions')
            ->where('attendance_sessions.batch_id', $batchId)
            ->when($semester !== null, fn ($q) => $q->join('course_offerings', 'attendance_sessions.course_offering_id', '=', 'course_offerings.id')->where('course_offerings.semester', $semester))
            ->count();

        $specialAttendances = $connection->table('special_attendances')
            ->where('batch_id', $batchId)
            ->when($semester !== null, fn ($q) => $q->where('semester', $semester))
            ->where('status', 'approved')
            ->get()
            ->groupBy('student_id');

        $records = $connection->table('attendance_records')
            ->join('attendance_sessions', 'attendance_records.attendance_session_id', '=', 'attendance_sessions.id')
            ->where('attendance_sessions.batch_id', $batchId)
            ->when($semester !== null, fn ($q) => $q->join('course_offerings', 'attendance_sessions.course_offering_id', '=', 'course_offerings.id')->where('course_offerings.semester', $semester))
            ->select('attendance_records.student_id', 'attendance_records.status')
            ->get()
            ->groupBy('student_id');

        $result = [];

        foreach ($students as $student) {
            $studentRecords = $records->get($student->id, collect());
            $presentCount = $studentRecords->where('status', 'present')->count();
            $dutyLeaveCount = $studentRecords->where('status', 'duty_leave')->count();

            $studentSpecials = $specialAttendances->get($student->id, collect());
            $specialCreditedHours = $studentSpecials->sum('credited_hours');

            $effectivePresent = $presentCount + $dutyLeaveCount + $specialCreditedHours;
            $percentage = $totalSessions > 0 ? round(($effectivePresent / max(1, $totalSessions)) * 100, 2) : 100.0;

            // R21 / R26 Tiers
            $tier = 'eligible';
            if ($regulationCode === 'REV2026') {
                if ($percentage < 65.0) {
                    $tier = 'detained';
                } elseif ($percentage < 75.0) {
                    $tier = $specialCreditedHours > 0 ? 'special_condonation' : 'condonation';
                }
            } else {
                if ($percentage < 60.0) {
                    $tier = 'detained';
                } elseif ($percentage < 75.0) {
                    $tier = 'condonation';
                }
            }

            $result[] = [
                'student_id' => $student->id,
                'roll_no' => $student->roll_no,
                'name' => (string) ($student->full_name ?? ''),
                'total_sessions' => $totalSessions,
                'present_count' => $presentCount,
                'duty_leave_count' => $dutyLeaveCount,
                'special_credited_hours' => $specialCreditedHours,
                'effective_present' => $effectivePresent,
                'percentage' => $percentage,
                'tier' => $tier,
            ];
        }

        return [
            'batch_id' => $batchId,
            'semester' => $semester,
            'regulation_code' => $regulationCode,
            'total_sessions' => $totalSessions,
            'students_summary' => $result,
        ];
    }
}
