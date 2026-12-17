<?php

declare(strict_types=1);

namespace App\Modules\Mentoring\Http\Controllers;

use App\Modules\Mentoring\Models\MentoringIntervention;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

class MentoringInterventionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = MentoringIntervention::query()->orderByDesc('created_at');

        if ($request->has('student_id')) {
            $query->where('student_id', $request->input('student_id'));
        }

        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->has('severity')) {
            $query->where('severity', $request->input('severity'));
        }

        $perPage = (int) $request->input('per_page', 15);
        $interventions = $query->paginate($perPage);

        return response()->json($interventions);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'student_id' => ['required', 'string', Rule::exists('tenant.students', 'id')],
            'semester' => ['required', 'integer', 'between:1,6'],
            'risk_category' => ['required', 'string', 'max:80'],
            'severity' => ['required', 'string', Rule::in(['low', 'medium', 'high', 'critical'])],
            'description' => ['required', 'string'],
            'action_taken' => ['nullable', 'string'],
            'status' => ['sometimes', 'string', Rule::in(['open', 'in_progress', 'resolved', 'closed'])],
        ]);

        $user = $request->user();
        abort_if($user === null, 401);

        $validated['initiated_by_user_id'] = (string) $user->id;
        $validated['status'] ??= 'open';

        $intervention = MentoringIntervention::create($validated);

        return response()->json($intervention, 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'risk_category' => ['sometimes', 'string', 'max:80'],
            'severity' => ['sometimes', 'string', Rule::in(['low', 'medium', 'high', 'critical'])],
            'description' => ['sometimes', 'string'],
            'action_taken' => ['nullable', 'string'],
            'status' => ['sometimes', 'string', Rule::in(['open', 'in_progress', 'resolved', 'closed'])],
            'closed_at' => ['nullable', 'date'],
        ]);

        $intervention = MentoringIntervention::findOrFail($id);

        if (isset($validated['status']) && in_array($validated['status'], ['resolved', 'closed']) && ! $intervention->closed_at) {
            $validated['closed_at'] ??= now();
        }

        $intervention->update($validated);

        return response()->json($intervention);
    }
}
