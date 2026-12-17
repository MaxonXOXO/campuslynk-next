<?php

declare(strict_types=1);

namespace App\Modules\Mentoring\Http\Controllers;

use App\Modules\Mentoring\Models\MentoringDiary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

class MentoringDiaryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = MentoringDiary::query()->orderByDesc('meeting_date');

        if ($request->has('student_id')) {
            $query->where('student_id', $request->input('student_id'));
        }

        if ($request->has('semester')) {
            $query->where('semester', $request->input('semester'));
        }

        if ($request->has('approval_status')) {
            $query->where('approval_status', $request->input('approval_status'));
        }

        $perPage = (int) $request->input('per_page', 15);
        $diaries = $query->paginate($perPage);

        return response()->json($diaries);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'student_id' => ['required', 'string', Rule::exists('tenant.students', 'id')],
            'semester' => ['required', 'integer', 'between:1,6'],
            'meeting_date' => ['required', 'date'],
            'meeting_mode' => ['required', 'string', Rule::in(['in_person', 'phone', 'online'])],
            'discussion_category' => ['required', 'string', 'max:80'],
            'summary_notes' => ['required', 'string'],
            'action_plan' => ['nullable', 'string'],
            'is_confidential' => ['sometimes', 'boolean'],
            'entry_source' => ['sometimes', 'string', Rule::in(['staff', 'student'])],
            'approval_status' => ['sometimes', 'string', Rule::in(['pending', 'approved', 'rejected'])],
        ]);

        $user = $request->user();
        abort_if($user === null, 401);

        $validated['mentor_user_id'] = (string) $user->id;
        $validated['approval_status'] ??= 'approved';
        $validated['entry_source'] ??= 'staff';

        $diary = MentoringDiary::create($validated);

        return response()->json($diary, 201);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'approval_status' => ['required', 'string', Rule::in(['approved', 'rejected'])],
        ]);

        $diary = MentoringDiary::findOrFail($id);
        $diary->update($validated);

        return response()->json($diary);
    }

    public function destroy(string $id): JsonResponse
    {
        $diary = MentoringDiary::findOrFail($id);
        $diary->delete();

        return response()->json(['message' => 'Mentoring diary deleted successfully.']);
    }
}
