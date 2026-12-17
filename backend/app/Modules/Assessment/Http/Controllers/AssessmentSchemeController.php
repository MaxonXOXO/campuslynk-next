<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AssessmentSchemeController
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $query = DB::connection('tenant')->table('assessment_schemes');

        if ($request->has('regulation_id')) {
            $query->where('regulation_id', $request->input('regulation_id'));
        }

        if ($request->has('course_type')) {
            $query->where('course_type', $request->input('course_type'));
        }

        $schemes = $query->orderBy('created_at', 'desc')->get();

        // Eager load components for each scheme
        $schemeIds = $schemes->pluck('id')->all();
        $components = [];
        if (! empty($schemeIds)) {
            $components = DB::connection('tenant')
                ->table('assessment_components')
                ->whereIn('assessment_scheme_id', $schemeIds)
                ->orderBy('weight_percentage', 'asc')
                ->get()
                ->groupBy('assessment_scheme_id');
        }

        $result = $schemes->map(function ($scheme) use ($components) {
            $scheme->components = $components[$scheme->id] ?? [];

            return $scheme;
        });

        return response()->json([
            'data' => $result,
        ]);
    }
}
