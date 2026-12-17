<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Actions;

use App\Modules\Assessment\Models\AssessmentItem;
use App\Modules\Assessment\Models\AssessmentScore;
use App\Modules\Assessment\Models\ConsolidatedCiaApproval;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SaveAssessmentScoresAction
{
    /**
     * @param  list<array{student_id: string, marks_obtained: float, is_absent?: bool, rubric_breakdown_json?: array<string, mixed>|null}>  $scores
     */
    public function execute(string $assessmentItemId, array $scores, string $actorUserId): int
    {
        $item = AssessmentItem::with('component.scheme')->findOrFail($assessmentItemId);
        $offeringId = $item->course_offering_id;

        // Find batch and semester for offering to check consolidated approval lock status
        // course_offerings relates to batches/semesters via academics schema or direct column
        $offering = DB::connection('tenant')->table('course_offerings')->where('id', $offeringId)->first();
        if ($offering) {
            $batchId = $offering->batch_id ?? null;
            $semester = $offering->semester ?? null;
            if ($batchId && $semester) {
                $approval = ConsolidatedCiaApproval::where('batch_id', $batchId)
                    ->where('semester', $semester)
                    ->first();
                if ($approval && $approval->status === 'locked') {
                    throw ValidationException::withMessages([
                        'assessment' => ['Cannot modify scores; consolidated CIA approvals are locked for this batch and semester.'],
                    ]);
                }
            }
        }

        $count = 0;
        DB::connection('tenant')->transaction(function () use ($item, $scores, $actorUserId, &$count) {
            foreach ($scores as $sc) {
                AssessmentScore::updateOrCreate(
                    [
                        'assessment_item_id' => $item->id,
                        'student_id' => $sc['student_id'],
                    ],
                    [
                        'marks_obtained' => $sc['marks_obtained'],
                        'is_absent' => $sc['is_absent'] ?? false,
                        'rubric_breakdown_json' => $sc['rubric_breakdown_json'] ?? null,
                        'entered_by_user_id' => $actorUserId,
                    ]
                );
                $count++;
            }
        });

        return $count;
    }
}
