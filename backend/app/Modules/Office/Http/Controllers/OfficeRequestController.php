<?php

declare(strict_types=1);

namespace App\Modules\Office\Http\Controllers;

use App\Modules\Office\Actions\CreateOfficeRequestAction;
use App\Modules\Office\Actions\ReviewOfficeRequestAction;
use App\Modules\Office\Models\OfficeRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

final class OfficeRequestController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $userId = $user !== null ? (string) $user->getAuthIdentifier() : null;

        $query = OfficeRequest::query()
            ->select('office_requests.*', 'users.name as requester_name', 'students.registration_number', 'students.admission_number')
            ->leftJoin('users', 'office_requests.requested_by_user_id', '=', 'users.id')
            ->leftJoin('students', 'office_requests.student_id', '=', 'students.id');

        if ($request->filled('status')) {
            $query->where('office_requests.status', $request->string('status'));
        }

        if ($request->filled('request_type')) {
            $query->where('office_requests.request_type', $request->string('request_type'));
        }

        if ($request->boolean('mine') && $userId !== null) {
            $query->where('office_requests.requested_by_user_id', $userId);
        }

        $perPage = max(1, min(100, (int) $request->input('per_page', 15)));
        $paginator = $query->latest('office_requests.created_at')->paginate($perPage);

        return response()->json($paginator);
    }

    public function store(Request $request, CreateOfficeRequestAction $action): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);
        $userId = (string) $user->getAuthIdentifier();

        $validated = $request->validate([
            'student_id' => ['nullable', 'string', 'size:26'],
            'request_type' => ['required', 'string', 'in:bonafide,transfer_certificate,conduct,course_completion,fee_clearance,other'],
            'purpose' => ['required', 'string'],
        ]);

        $officeRequest = $action->execute($validated, $userId);

        return response()->json(['data' => $officeRequest], 201);
    }

    public function review(Request $request, string $id, ReviewOfficeRequestAction $action): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);
        $userId = (string) $user->getAuthIdentifier();

        $officeRequest = OfficeRequest::findOrFail($id);

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:under_review,approved,issued,rejected'],
            'remarks' => ['nullable', 'string'],
        ]);

        $updated = $action->execute($officeRequest, $validated, $userId);

        return response()->json(['data' => $updated]);
    }
}
