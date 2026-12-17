<?php

declare(strict_types=1);

namespace App\Modules\Organisation\Http\Controllers;

use App\Core\Contracts\ScopeAuthorizerContract;
use App\Core\Http\ProblemDetails;
use App\Core\Tenancy\TenantContext;
use App\Modules\Organisation\Actions\CreateBatchAction;
use App\Modules\Organisation\Actions\PreviewBatchPromotionAction;
use App\Modules\Organisation\Actions\PromoteBatchSemesterAction;
use App\Modules\Organisation\Actions\UpdateBatchAction;
use App\Modules\Organisation\Contracts\BatchStudentCountContract;
use App\Modules\Organisation\Http\Requests\CreateBatchRequest;
use App\Modules\Organisation\Http\Resources\BatchResource;
use App\Modules\Organisation\Models\Batch;
use App\Modules\Organisation\Models\Department;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

class BatchController
{
    public function __construct(
        protected ScopeAuthorizerContract $authorizer
    ) {}

    public function index(Request $request, BatchStudentCountContract $studentCounts): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();

        $batches = Batch::visibleTo($user, 'organisation.batch.view')
            ->orderBy('name')
            ->paginate(25);

        /** @var list<Batch> $items */
        $items = $batches->items();
        $batchIds = array_map(static fn (Batch $batch): string => $batch->id, $items);
        $counts = $studentCounts->countActiveByBatchIds($batchIds);

        foreach ($items as $batch) {
            $batch->setAttribute('active_students_count', $counts[$batch->id] ?? 0);
        }

        return response()->json([
            'data' => BatchResource::collection($items),
            'meta' => [
                'current_page' => $batches->currentPage(),
                'last_page' => $batches->lastPage(),
                'per_page' => $batches->perPage(),
                'total' => $batches->total(),
            ],
            'links' => [
                'self' => $request->fullUrl(),
            ],
        ]);
    }

    public function store(CreateBatchRequest $request, CreateBatchAction $action): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();

        /** @var Department $homeDepartment */
        $homeDepartment = Department::findOrFail((string) $request->validated('home_department_id'));

        if (! $this->authorizer->can($user, 'organisation.batch.create', $homeDepartment)) {
            return response()->json([
                'type' => ProblemDetails::type('forbidden'),
                'title' => 'Forbidden',
                'status' => 403,
                'detail' => 'You do not have permission to create a batch in this department.',
            ], 403, ['Content-Type' => 'application/problem+json']);
        }

        $batch = $action->execute(
            programId: (string) $request->validated('program_id'),
            homeDepartmentId: (string) $request->validated('home_department_id'),
            academicYearId: (string) $request->validated('academic_year_id'),
            regulationId: (string) $request->validated('regulation_id'),
            name: (string) $request->validated('name'),
            entryType: (string) ($request->validated('entry_type') ?? 'regular'),
            currentSemester: (int) ($request->validated('current_semester') ?? 1)
        );

        return response()->json([
            'data' => new BatchResource($batch),
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
            'links' => [
                'self' => url("/api/v1/batches/{$batch->id}"),
            ],
        ], Response::HTTP_CREATED);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();

        /** @var Batch $batch */
        $batch = Batch::findOrFail($id);

        if (! $this->authorizer->can($user, 'organisation.batch.view', $batch)) {
            return response()->json([
                'type' => ProblemDetails::type('forbidden'),
                'title' => 'Forbidden',
                'status' => 403,
                'detail' => 'You do not have permission to view this batch.',
            ], 403, ['Content-Type' => 'application/problem+json']);
        }

        return response()->json([
            'data' => new BatchResource($batch),
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
            'links' => [
                'self' => url("/api/v1/batches/{$batch->id}"),
            ],
        ]);
    }

    public function update(Request $request, string $id, UpdateBatchAction $action): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();

        /** @var Batch $batch */
        $batch = Batch::findOrFail($id);

        if (! $this->authorizer->can($user, 'organisation.batch.create', $batch)) {
            return response()->json([
                'type' => ProblemDetails::type('forbidden'),
                'title' => 'Forbidden',
                'status' => 403,
                'detail' => 'You do not have permission to update this batch.',
            ], 403, ['Content-Type' => 'application/problem+json']);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'entry_type' => ['sometimes', 'string', 'in:regular,lateral'],
            'status' => ['prohibited'],
        ]);

        $updated = $action->execute($batch, $validated);

        return response()->json([
            'data' => new BatchResource($updated),
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
            'links' => [
                'self' => url("/api/v1/batches/{$updated->id}"),
            ],
        ]);
    }

    public function promote(Request $request, string $id, PromoteBatchSemesterAction $action): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();

        /** @var Batch $batch */
        $batch = Batch::findOrFail($id);

        if (! $this->authorizer->can($user, 'organisation.batch.promote_semester', $batch)) {
            return response()->json([
                'type' => ProblemDetails::type('forbidden'),
                'title' => 'Forbidden',
                'status' => 403,
                'detail' => 'You do not have permission to promote this batch.',
            ], 403, ['Content-Type' => 'application/problem+json']);
        }

        $validated = $request->validate([
            'expected_current_semester' => ['required', 'integer', 'between:1,6'],
        ]);
        $expectedSemester = (int) $validated['expected_current_semester'];

        $rawIdempotencyKey = trim((string) $request->header('Idempotency-Key', ''));
        $cacheKey = null;
        if ($rawIdempotencyKey !== '') {
            $tenant = app(TenantContext::class)->getTenant();
            $tenantId = $tenant !== null ? $tenant->id : 'default';
            $userId = (string) $user->getAuthIdentifier();
            $cacheKey = 'batch_promote:'.hash('sha256', "{$tenantId}|{$userId}|{$batch->id}|{$rawIdempotencyKey}");

            /** @var array<string, mixed>|null $cached */
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return response()->json($cached);
            }
        }

        if ($batch->current_semester !== $expectedSemester) {
            return response()->json([
                'type' => ProblemDetails::type('conflict'),
                'title' => 'Stale promotion preview',
                'status' => 409,
                'detail' => "Batch [{$batch->name}] is currently in Semester {$batch->current_semester}, not Semester {$expectedSemester}. Refresh the preview and review again.",
            ], 409, ['Content-Type' => 'application/problem+json']);
        }

        try {
            $promoted = $action->execute($batch);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'type' => ProblemDetails::type('validation-error'),
                'title' => 'Promotion rejected',
                'status' => 422,
                'detail' => $e->getMessage(),
            ], 422, ['Content-Type' => 'application/problem+json']);
        }

        $payload = [
            'data' => (new BatchResource($promoted))->resolve($request),
            'meta' => [
                'timestamp' => now()->toIso8601String(),
                'message' => "Batch successfully promoted to Semester {$promoted->current_semester}.",
            ],
            'links' => [
                'self' => url("/api/v1/batches/{$promoted->id}"),
            ],
        ];

        if ($cacheKey !== null) {
            DB::connection('tenant')->afterCommit(static function () use ($cacheKey, $payload): void {
                Cache::put($cacheKey, $payload, now()->addMinutes(10));
            });
        }

        return response()->json($payload);
    }

    public function promotionPreview(Request $request, string $id, PreviewBatchPromotionAction $action): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();

        /** @var Batch $batch */
        $batch = Batch::findOrFail($id);

        if (! $this->authorizer->can($user, 'organisation.batch.promote_semester', $batch)) {
            return response()->json([
                'type' => ProblemDetails::type('forbidden'),
                'title' => 'Forbidden',
                'status' => 403,
                'detail' => 'You do not have permission to preview promotion for this batch.',
            ], 403, ['Content-Type' => 'application/problem+json']);
        }

        return response()->json([
            'data' => $action->execute($batch),
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
            'links' => [
                'self' => url("/api/v1/batches/{$batch->id}/promotion-preview"),
            ],
        ]);
    }
}
