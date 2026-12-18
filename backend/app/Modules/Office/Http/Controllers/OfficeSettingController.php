<?php

declare(strict_types=1);

namespace App\Modules\Office\Http\Controllers;

use App\Modules\Office\Actions\UpdateOfficeSettingsAction;
use App\Modules\Office\Models\OfficeSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

final class OfficeSettingController extends Controller
{
    public function index(): JsonResponse
    {
        $rows = OfficeSetting::all();
        $settings = $rows->pluck('value', 'key')->all();

        return response()->json([
            'data' => [
                'settings' => $settings,
                'rows' => $rows,
            ],
        ]);
    }

    public function update(Request $request, UpdateOfficeSettingsAction $action): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);
        $userId = (string) $user->getAuthIdentifier();

        $validated = $request->validate([
            'settings' => ['required', 'array'],
            'settings.*' => ['nullable', 'string'],
        ]);

        $action->execute($validated['settings'], $userId);

        $rows = OfficeSetting::all();
        $settings = $rows->pluck('value', 'key')->all();

        return response()->json([
            'data' => [
                'settings' => $settings,
                'rows' => $rows,
            ],
        ]);
    }
}
