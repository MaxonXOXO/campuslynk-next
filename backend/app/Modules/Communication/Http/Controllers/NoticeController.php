<?php

declare(strict_types=1);

namespace App\Modules\Communication\Http\Controllers;

use App\Modules\Communication\Models\Notice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

class NoticeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Notice::query()->orderByDesc('is_pinned')->orderByDesc('published_at');

        if ($request->has('audience')) {
            $query->where('audience', $request->input('audience'));
        }

        if ($request->has('category')) {
            $query->where('category', $request->input('category'));
        }

        $perPage = (int) $request->input('per_page', 15);
        $notices = $query->paginate($perPage);

        return response()->json($notices);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'department_id' => ['nullable', 'string', Rule::exists('tenant.departments', 'id')],
            'batch_id' => ['nullable', 'string', Rule::exists('tenant.batches', 'id')],
            'title' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string'],
            'category' => ['sometimes', 'string', Rule::in(['general', 'academic', 'exam', 'event', 'urgent'])],
            'audience' => ['sometimes', 'string', Rule::in(['all', 'staff', 'students', 'parents'])],
            'is_pinned' => ['sometimes', 'boolean'],
            'published_at' => ['sometimes', 'date'],
            'expires_at' => ['nullable', 'date'],
        ]);

        $user = $request->user();
        abort_if($user === null, 401);

        $validated['published_by_user_id'] = (string) $user->id;
        $validated['category'] ??= 'general';
        $validated['audience'] ??= 'all';
        $validated['published_at'] ??= now();

        $notice = Notice::create($validated);

        return response()->json($notice, 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'max:200'],
            'body' => ['sometimes', 'string'],
            'category' => ['sometimes', 'string', Rule::in(['general', 'academic', 'exam', 'event', 'urgent'])],
            'audience' => ['sometimes', 'string', Rule::in(['all', 'staff', 'students', 'parents'])],
            'is_pinned' => ['sometimes', 'boolean'],
            'expires_at' => ['nullable', 'date'],
        ]);

        $notice = Notice::findOrFail($id);
        $notice->update($validated);

        return response()->json($notice);
    }

    public function destroy(string $id): JsonResponse
    {
        $notice = Notice::findOrFail($id);
        $notice->delete();

        return response()->json(['message' => 'Notice deleted successfully.']);
    }
}
