<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Http\Controllers;

use App\Modules\Attendance\Contracts\AttendanceSummaryContract;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class AttendanceSummaryController extends Controller
{
    public function index(Request $request, AttendanceSummaryContract $summaryContract): JsonResponse
    {
        $validated = $request->validate([
            'batch_id' => ['required', 'string'],
            'semester' => ['nullable', 'integer'],
            'regulation_code' => ['nullable', 'string'],
        ]);

        $summary = $summaryContract->getBatchSummary(
            $validated['batch_id'],
            isset($validated['semester']) ? (int) $validated['semester'] : null,
            $validated['regulation_code'] ?? 'REV2026'
        );

        return response()->json($summary);
    }
}
