<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Http\Controllers;

use App\Modules\Assessment\Actions\SaveAssessmentScoresAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AssessmentScoreController
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $request->validate([
            'assessment_item_id' => ['required', 'string', 'exists:tenant.assessment_items,id'],
        ]);

        $assessmentItemId = $request->input('assessment_item_id');

        $scores = DB::connection('tenant')
            ->table('assessment_scores')
            ->where('assessment_item_id', $assessmentItemId)
            ->get();

        // Enrich with student details from students, users, batch_enrollments
        $studentIds = $scores->pluck('student_id')->unique()->all();
        $studentDetails = [];

        if (! empty($studentIds)) {
            $studentRows = DB::connection('tenant')
                ->table('students')
                ->join('users', 'students.user_id', '=', 'users.id')
                ->whereIn('students.id', $studentIds)
                ->select(
                    'students.id as student_id',
                    'students.registration_number',
                    'students.admission_number',
                    'users.name as student_name',
                    'users.email as student_email'
                )
                ->get()
                ->keyBy('student_id');

            $studentDetails = $studentRows->all();
        }

        $result = $scores->map(function ($score) use ($studentDetails) {
            $details = $studentDetails[$score->student_id] ?? null;
            $score->student_registration_number = $details?->registration_number;
            $score->student_admission_number = $details?->admission_number;
            $score->student_name = $details?->student_name;
            $score->student_email = $details?->student_email;

            return $score;
        });

        return response()->json([
            'data' => $result,
        ]);
    }

    public function bulkStore(Request $request, SaveAssessmentScoresAction $action): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $validated = $request->validate([
            'assessment_item_id' => ['required', 'string', 'exists:tenant.assessment_items,id'],
            'scores' => ['required', 'array', 'min:1'],
            'scores.*.student_id' => ['required', 'string', 'exists:tenant.students,id'],
            'scores.*.marks_obtained' => ['required', 'numeric', 'min:0'],
            'scores.*.is_absent' => ['nullable', 'boolean'],
            'scores.*.rubric_breakdown_json' => ['nullable', 'array'],
        ]);

        $count = $action->execute(
            $validated['assessment_item_id'],
            $validated['scores'],
            (string) $user->id
        );

        return response()->json([
            'message' => 'Scores saved successfully.',
            'count' => $count,
        ]);
    }
}
