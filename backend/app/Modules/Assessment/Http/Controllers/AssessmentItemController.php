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
            'co_weights_json' => ['nullable', 'array'],
            'item_date' => ['nullable', 'date'],
            'is_published' => ['sometimes', 'boolean'],
        ]);

        $id = (string) Str::ulid();
        $now = now();

        DB::connection('tenant')->table('assessment_items')->insert([
            'id' => $id,
            'course_offering_id' => $validated['course_offering_id'],
            'assessment_component_id' => $validated['assessment_component_id'],
            'title' => $validated['title'],
            'max_marks' => $validated['max_marks'],
            'co_weights_json' => isset($validated['co_weights_json']) ? json_encode($validated['co_weights_json']) : null,
            'item_date' => $validated['item_date'] ?? null,
            'is_published' => $validated['is_published'] ?? true,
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
            'co_weights_json' => ['nullable', 'array'],
            'item_date' => ['nullable', 'date'],
            'is_published' => ['sometimes', 'boolean'],
        ]);

        $updateData = [];
        if (isset($validated['title'])) {
            $updateData['title'] = $validated['title'];
        }
        if (isset($validated['max_marks'])) {
            $updateData['max_marks'] = $validated['max_marks'];
        }
        if (array_key_exists('co_weights_json', $validated)) {
            $updateData['co_weights_json'] = $validated['co_weights_json'] !== null ? json_encode($validated['co_weights_json']) : null;
        }
        if (array_key_exists('item_date', $validated)) {
            $updateData['item_date'] = $validated['item_date'];
        }
        if (isset($validated['is_published'])) {
            $updateData['is_published'] = $validated['is_published'];
        }
        $updateData['updated_at'] = now();

        DB::connection('tenant')->table('assessment_items')->where('id', $id)->update($updateData);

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
