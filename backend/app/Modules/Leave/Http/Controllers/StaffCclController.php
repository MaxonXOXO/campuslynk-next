<?php

declare(strict_types=1);

namespace App\Modules\Leave\Http\Controllers;

use App\Modules\Leave\Models\StaffCclCredit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class StaffCclController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = StaffCclCredit::query();

        if ($request->has('staff_user_id')) {
            $query->where('staff_user_id', $request->input('staff_user_id'));
        }

        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        return response()->json([
            'success' => true,
            'data' => $query->latest()->paginate($request->integer('per_page', 15)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'staff_user_id' => ['required', 'string', 'exists:tenant.users,id'],
            'duty_date' => ['required', 'date'],
            'earned_days' => ['required', 'numeric', 'min:0.5'],
            'valid_until' => ['required', 'date', 'after_or_equal:duty_date'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $user = $request->user();
        abort_if($user === null, 401);

        $ccl = StaffCclCredit::create([
            ...$validated,
            'used_days' => 0,
            'credited_by_user_id' => (string) $user->id,
            'status' => 'active',
        ]);

        return response()->json([
            'success' => true,
            'data' => $ccl,
        ], 201);
    }
}
