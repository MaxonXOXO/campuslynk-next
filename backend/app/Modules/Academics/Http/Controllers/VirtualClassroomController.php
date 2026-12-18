<?php

declare(strict_types=1);

namespace App\Modules\Academics\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class VirtualClassroomController
{
    public function show(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $tenantConn = DB::connection('tenant');
        $schemaConn = Schema::connection('tenant');

        abort_if(! $schemaConn->hasTable('course_offerings'), 404);

        // 1. Fetch offering joined with courses, batches, academic_years, regulations, and departments
        $offeringQuery = $tenantConn->table('course_offerings')
            ->leftJoin('courses', 'course_offerings.course_id', '=', 'courses.id')
            ->leftJoin('batches', 'course_offerings.batch_id', '=', 'batches.id')
            ->leftJoin('academic_years', 'course_offerings.academic_year_id', '=', 'academic_years.id')
            ->leftJoin('regulations', 'courses.regulation_id', '=', 'regulations.id')
            ->leftJoin('departments', 'courses.department_id', '=', 'departments.id')
            ->where('course_offerings.id', $id)
            ->select([
                'course_offerings.id',
                'course_offerings.academic_year_id',
                'course_offerings.batch_id',
                'course_offerings.course_id',
                'course_offerings.semester',
                'course_offerings.status',
                'courses.regulation_id as regulation_id',
                'courses.code as course_code',
                'courses.name as course_name',
                'courses.course_type as course_type',
                'courses.credits as course_credits',
                'courses.department_id as course_department_id',
                'batches.name as batch_name',
                'batches.scope_label as batch_scope_label',
                'academic_years.label as academic_year_label',
                'regulations.code as regulation_code',
                'regulations.name as regulation_name',
                'departments.name as department_name',
            ]);

        if ($schemaConn->hasColumn('course_offerings', 'assessment_scheme_id')) {
            $offeringQuery->addSelect('course_offerings.assessment_scheme_id');
        }

        $offering = $offeringQuery->first();
        abort_if($offering === null, 404);

        $courseType = isset($offering->course_type) ? (string) $offering->course_type : 'theory';
        $regulationId = isset($offering->regulation_id) ? (string) $offering->regulation_id : null;
        $batchId = (string) $offering->batch_id;
        $schemeIdOverride = property_exists($offering, 'assessment_scheme_id') && $offering->assessment_scheme_id !== null
            ? (string) $offering->assessment_scheme_id
            : null;

        // 2. Fetch assigned staff
        $assignments = [];
        if ($schemaConn->hasTable('course_assignments')) {
            $assignments = $tenantConn->table('course_assignments')
                ->leftJoin('users', 'course_assignments.staff_user_id', '=', 'users.id')
                ->where('course_assignments.course_offering_id', $id)
                ->whereRaw('course_assignments.is_active IS TRUE')
                ->select([
                    'course_assignments.id',
                    'course_assignments.staff_user_id',
                    'course_assignments.sub_batch_id',
                    'course_assignments.role',
                    'users.name as user_name',
                    'users.email as user_email',
                ])
                ->get()
                ->all();
        }

        // 3. Fetch sub-batches for offering's batch_id
        $subBatches = [];
        if ($schemaConn->hasTable('sub_batches') && $batchId !== '') {
            $subBatches = $tenantConn->table('sub_batches')
                ->where('batch_id', $batchId)
                ->orderBy('name')
                ->get()
                ->all();
        }

        // 4. Fetch assessment scheme & components
        $scheme = null;
        $componentNames = [];
        if ($schemaConn->hasTable('assessment_schemes')) {
            $schemeRow = null;
            if ($schemeIdOverride !== null && $schemeIdOverride !== '') {
                $schemeRow = $tenantConn->table('assessment_schemes')
                    ->where('id', $schemeIdOverride)
                    ->first();
            }
            if ($schemeRow === null && $regulationId !== null && $regulationId !== '') {
                $schemeRow = $tenantConn->table('assessment_schemes')
                    ->where('regulation_id', $regulationId)
                    ->where('course_type', $courseType)
                    ->first();
            }

            if ($schemeRow !== null) {
                $components = [];
                if ($schemaConn->hasTable('assessment_components')) {
                    $components = $tenantConn->table('assessment_components')
                        ->where('assessment_scheme_id', (string) $schemeRow->id)
                        ->orderBy('sort_order', 'asc')
                        ->get()
                        ->all();

                    foreach ($components as $comp) {
                        $componentNames[(string) $comp->id] = (string) $comp->name;
                    }
                }
                $schemeArray = (array) $schemeRow;
                $schemeArray['components'] = $components;
                $scheme = $schemeArray;
            }
        }

        // 5. Fetch active enrolled students
        $students = [];
        if ($schemaConn->hasTable('batch_enrollments') && $batchId !== '') {
            $hasStudentUserId = $schemaConn->hasTable('students') && $schemaConn->hasColumn('students', 'user_id');

            $studentQuery = $tenantConn->table('batch_enrollments')
                ->where('batch_enrollments.batch_id', $batchId)
                ->whereRaw('batch_enrollments.is_active IS TRUE');

            if ($schemaConn->hasTable('students')) {
                $studentQuery->leftJoin('students', 'batch_enrollments.student_id', '=', 'students.id');
            }

            if ($schemaConn->hasTable('users')) {
                if ($hasStudentUserId) {
                    $studentQuery->leftJoin('users', 'students.user_id', '=', 'users.id');
                } else {
                    $studentQuery->leftJoin('users', 'batch_enrollments.student_id', '=', 'users.id');
                }
            }

            $selectCols = [
                'batch_enrollments.id as enrollment_id',
                'batch_enrollments.student_id',
                'batch_enrollments.roll_number',
            ];

            if ($schemaConn->hasTable('students')) {
                $selectCols[] = 'students.registration_number';
                $selectCols[] = 'students.admission_number';
            }

            if ($schemaConn->hasTable('users')) {
                $selectCols[] = 'users.name as student_name';
                $selectCols[] = 'users.email as student_email';
            }

            $students = $studentQuery
                ->select($selectCols)
                ->orderBy('batch_enrollments.roll_number', 'asc')
                ->get()
                ->all();
        }

        // 6. Fetch assessment items
        $items = [];
        if ($schemaConn->hasTable('assessment_items')) {
            $rawItems = $tenantConn->table('assessment_items')
                ->where('course_offering_id', $id)
                ->orderBy('created_at', 'asc')
                ->get();

            $items = $rawItems->map(static function (object $item) use ($componentNames): array {
                $row = (array) $item;
                $compId = isset($item->assessment_component_id) ? (string) $item->assessment_component_id : '';
                $row['component_name'] = $componentNames[$compId] ?? 'Component';

                return $row;
            })->all();
        }

        // 7. Fetch CIA summaries
        $ciaSummaries = [];
        if ($schemaConn->hasTable('cia_summaries')) {
            $ciaSummaries = $tenantConn->table('cia_summaries')
                ->where('course_offering_id', $id)
                ->get()
                ->all();
        }

        // 8. Attendance summary (sessions count + per-student present/absent/duty_leave counts)
        $totalSessions = 0;
        $attendanceByStudent = [];
        if ($schemaConn->hasTable('attendance_sessions')) {
            $sessionsQuery = $tenantConn->table('attendance_sessions')
                ->where('course_offering_id', $id);
            $totalSessions = (int) $sessionsQuery->count();
            $sessionIds = $sessionsQuery->pluck('id')->all();

            if (! empty($sessionIds) && $schemaConn->hasTable('attendance_records')) {
                $records = $tenantConn->table('attendance_records')
                    ->whereIn('attendance_session_id', $sessionIds)
                    ->get();

                $groupedRecords = $records->groupBy('student_id');
                foreach ($groupedRecords as $studentId => $studentRecords) {
                    $present = $studentRecords->where('status', 'present')->count();
                    $absent = $studentRecords->where('status', 'absent')->count();
                    $dutyLeave = $studentRecords->where('status', 'duty_leave')->count();
                    $attendanceByStudent[(string) $studentId] = [
                        'present' => $present,
                        'absent' => $absent,
                        'duty_leave' => $dutyLeave,
                        'total' => $studentRecords->count(),
                    ];
                }
            }
        }

        // 9. Weekly timetable slots
        $timetableSlots = [];
        if ($schemaConn->hasTable('timetable_slots')) {
            $rawSlots = $tenantConn->table('timetable_slots')
                ->where('course_offering_id', $id)
                ->whereRaw('is_active IS TRUE')
                ->orderBy('day_of_week')
                ->orderBy('period_number')
                ->get();

            $timetableSlots = $rawSlots->map(static function (object $slot) use ($courseType): array {
                $slotArray = (array) $slot;
                $slotArray['is_practicum_theory_slot'] = ($courseType === 'practicum');

                return $slotArray;
            })->all();
        }

        return response()->json([
            'data' => [
                'offering' => $offering,
                'assignments' => $assignments,
                'sub_batches' => $subBatches,
                'scheme' => $scheme,
                'students' => $students,
                'items' => $items,
                'cia_summaries' => $ciaSummaries,
                'attendance' => [
                    'total_sessions' => $totalSessions,
                    'by_student' => $attendanceByStudent,
                ],
                'timetable_slots' => $timetableSlots,
            ],
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }
}
