<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Actions\GetStaffPickerAction;
use App\Modules\Identity\Http\Requests\StaffPickerRequest;
use App\Modules\Identity\Models\User;
use Illuminate\Http\JsonResponse;

class StaffPickerController
{
    public function index(StaffPickerRequest $request, GetStaffPickerAction $action): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $search = (string) $request->validated('search');
        $perPageRaw = $request->validated('per_page');
        $perPage = is_numeric($perPageRaw) ? (int) $perPageRaw : GetStaffPickerAction::DEFAULT_PER_PAGE;

        $result = $action->execute($actor, $search, $perPage);

        return response()->json([
            'data' => $result['data'],
            'meta' => [
                ...$result['meta'],
                'timestamp' => now()->toIso8601String(),
            ],
            'links' => [
                'self' => $request->fullUrl(),
            ],
        ]);
    }
}
