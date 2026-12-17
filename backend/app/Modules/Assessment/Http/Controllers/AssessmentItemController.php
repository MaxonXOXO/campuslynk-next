<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AssessmentItemController
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $query = DB::connection('tenant')->table('assessment_items');

        if ($request->has('course_offering_id')) {
            $query->where('course_offering_id', $request->input('course_offering_id'));
        }

        $items = $query->orderBy('created_at', 'asc')->get();

        return response()->json([
            'data' => $items,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $validated = $request->validate([
            'assessment_component_id' => ['required', 'string', 'exists:tenant.assessment_components,id'],
            'course_offering_id' => ['required', 'string', 'exists:tenant.course_offerings,id'],
            'title' => ['required', 'string', 'max:255'],
            'max_marks' => ['required', 'numeric', 'min:0'],
            'weightage' => ['required', 'numeric', 'min:0'],
            'conducted_at' => ['nullable', 'date'],
        ]);

        $id = (string) Str::ulid();
        $now = now();

        DB::connection('tenant')->table('assessment_items')->insert([
            'id' => $id,
            'assessment_component_id' => $validated['assessment_component_id'],
            'course_offering_id' => $validated['course_offering_id'],
            'title' => $validated['title'],
            'max_marks' => $validated['max_marks'],
            'weightage' => $validated['weightage'],
            'conducted_at' => $validated['conducted_at'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $item = DB::connection('tenant')->table('assessment_items')->where('id', $id)->first();

        return response()->json([
            'data' => $item,
        ], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $exists = DB::connection('tenant')->table('assessment_items')->where('id', $id)->exists();
        abort_if(! $exists, 404);

        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'max:255'],
            'max_marks' => ['sometimes', 'numeric', 'min:0'],
            'weightage' => ['sometimes', 'numeric', 'min:0'],
            'conducted_at' => ['nullable', 'date'],
        ]);

        $validated['updated_at'] = now();

        DB::connection('tenant')->table('assessment_items')->where('id', $id)->update($validated);

        $item = DB::connection('tenant')->table('assessment_items')->where('id', $id)->first();

        return response()->json([
            'data' => $item,
        ]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $deleted = DB::connection('tenant')->table('assessment_items')->where('id', $id)->delete();
        abort_if(! $deleted, 404);

        return response()->json(null, 204);
    }
}
