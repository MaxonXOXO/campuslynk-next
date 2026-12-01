<?php

declare(strict_types=1);

namespace App\Modules\Organisation\Http\Controllers;

use App\Modules\Organisation\Actions\CreateRegulationAction;
use App\Modules\Organisation\Models\Regulation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class RegulationController
{
    public function index(Request $request): JsonResponse
    {
        $regulations = Regulation::orderByDesc('effective_from_year')->get();

        return response()->json([
            'data' => $regulations->map(fn (Regulation $r) => [
                'id' => $r->id,
                'code' => $r->code,
                'name' => $r->name,
                'effective_from_year' => $r->effective_from_year,
                'config' => $r->config_json,
            ]),
            'meta' => [
                'total' => $regulations->count(),
            ],
            'links' => [
                'self' => $request->fullUrl(),
            ],
        ]);
    }

    public function store(Request $request, CreateRegulationAction $action): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32', Rule::unique('tenant.regulations', 'code')],
            'name' => ['required', 'string', 'max:100'],
            'effective_from_year' => ['required', 'integer', 'min:1950', 'max:2100'],
        ]);

        $regulation = $action->execute(
            code: (string) $validated['code'],
            name: (string) $validated['name'],
            effectiveFromYear: (int) $validated['effective_from_year'],
        );

        return response()->json([
            'data' => [
                'id' => $regulation->id,
                'code' => $regulation->code,
                'name' => $regulation->name,
                'effective_from_year' => $regulation->effective_from_year,
                'config' => $regulation->config_json,
            ],
            'links' => [
                'self' => url('/api/v1/regulations'),
            ],
        ], Response::HTTP_CREATED);
    }
}
