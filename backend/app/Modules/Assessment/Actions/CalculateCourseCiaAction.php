<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Actions;

use App\Modules\Assessment\Models\AssessmentComponent;
use App\Modules\Assessment\Models\AssessmentItem;
use App\Modules\Assessment\Models\AssessmentScheme;
use App\Modules\Assessment\Models\CiaSummary;
use App\Modules\Assessment\Services\CiaCalculationEngine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class CalculateCourseCiaAction
{
    /**
     * @return list<array<string, mixed>>
     */
    public function execute(string $courseOfferingId): array
    {
        $conn = DB::connection('tenant');
        $offering = $conn->table('course_offerings')->where('id', $courseOfferingId)->first();
        if (! $offering || ! $offering->assessment_scheme_id) {
            return [];
        }

        /** @var AssessmentScheme $scheme */
        $scheme = AssessmentScheme::findOrFail((string) $offering->assessment_scheme_id);
        $componentModels = AssessmentComponent::where('assessment_scheme_id', $scheme->id)
            ->orderBy('sort_order')
            ->get();

        /** @var list<array<string, mixed>> $components */
        $components = array_values($componentModels->map(static fn (AssessmentComponent $c): array => $c->toArray())->all());
        /** @var array<string, mixed> $schemeArray */
        $schemeArray = $scheme->toArray();

        $items = AssessmentItem::where('course_offering_id', $courseOfferingId)->get();
        $itemIds = $items->pluck('id')->all();

        /** @var array<string, list<array{component_code: string, marks_obtained: float, max_marks: float, is_absent?: bool}>> $scores */
        $scores = [];
        if (count($itemIds) > 0) {
            $rawScores = $conn->table('assessment_scores')
                ->whereIn('assessment_item_id', $itemIds)
                ->get();

            $componentCodeById = $componentModels->pluck('code', 'id')->all();
            $itemComponentMap = [];
            $itemMaxMap = [];
            foreach ($items as $it) {
                $itemComponentMap[(string) $it->id] = (string) ($componentCodeById[$it->assessment_component_id] ?? '');
                $itemMaxMap[(string) $it->id] = (float) $it->max_marks;
            }

            foreach ($rawScores as $sc) {
                $itemId = (string) $sc->assessment_item_id;
                $studentId = (string) $sc->student_id;
                $scores[$studentId][] = [
                    'component_code' => $itemComponentMap[$itemId] ?? '',
                    'marks_obtained' => (float) $sc->marks_obtained,
                    'max_marks' => $itemMaxMap[$itemId] ?? 1.0,
                    'is_absent' => (bool) $sc->is_absent,
                ];
            }
        }

        $batchId = $offering->batch_id ?? null;
        $students = collect();
        if ($batchId) {
            $students = $conn->table('batch_enrollments')
                ->where('batch_id', $batchId)
                ->whereRaw('is_active is true')
                ->get();
        }

        $hasAttendanceTables = Schema::connection('tenant')->hasTable('attendance_records')
            && Schema::connection('tenant')->hasTable('attendance_sessions');

        $engine = new CiaCalculationEngine;
        $results = [];

        foreach ($students as $enrollment) {
            $studentId = (string) $enrollment->student_id;
            $studentScores = $scores[$studentId] ?? [];

            $attendancePct = 85.0;
            if ($hasAttendanceTables) {
                $totalSessions = $conn->table('attendance_sessions')
                    ->where('course_offering_id', $courseOfferingId)
                    ->count();
                if ($totalSessions > 0) {
                    $presentCount = $conn->table('attendance_records')
                        ->join('attendance_sessions', 'attendance_sessions.id', '=', 'attendance_records.attendance_session_id')
                        ->where('attendance_sessions.course_offering_id', $courseOfferingId)
                        ->where('attendance_records.student_id', $studentId)
                        ->whereIn('attendance_records.status', ['present', 'duty_leave'])
                        ->count();
                    $attendancePct = ($presentCount / $totalSessions) * 100.0;
                }
            }

            /** @var CiaSummary|null $existing */
            $existing = CiaSummary::where('course_offering_id', $courseOfferingId)
                ->where('student_id', $studentId)
                ->first();
            $eseMarks = $existing !== null && $existing->ese_marks !== null ? (float) $existing->ese_marks : null;

            $computed = $engine->calculateStudent(
                scheme: $schemeArray,
                components: $components,
                itemScores: $studentScores,
                attendancePct: $attendancePct,
                eseMarks: $eseMarks
            );

            $summary = CiaSummary::updateOrCreate(
                [
                    'course_offering_id' => $courseOfferingId,
                    'student_id' => $studentId,
                ],
                [
                    'component_totals_json' => $computed['component_totals'],
                    'attendance_pct' => $computed['attendance_pct'],
                    'attendance_marks' => $computed['attendance_marks'],
                    'total_cia' => $computed['total_cia'],
                    'ese_marks' => $computed['ese_marks'],
                    'total_marks' => $computed['total_marks'],
                    'is_cia_eligible' => $computed['is_cia_eligible'],
                    'pass_status' => $computed['pass_status'],
                ]
            );

            $results[] = $summary->toArray();
        }

        return $results;
    }
}
