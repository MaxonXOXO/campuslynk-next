<?php

declare(strict_types=1);

namespace App\Modules\Students\Http\Controllers;

use App\Core\Http\ProblemDetails;
use App\Modules\Students\Actions\CommitStudentImportAction;
use App\Modules\Students\Actions\DownloadStudentImportTemplateAction;
use App\Modules\Students\Actions\IssueBatchCredentialsAction;
use App\Modules\Students\Actions\ListStudentImportsAction;
use App\Modules\Students\Actions\PreviewStudentImportAction;
use App\Modules\Students\Actions\ShowStudentImportAction;
use App\Modules\Students\Exceptions\StudentConflictException;
use App\Modules\Students\Http\Requests\CommitStudentImportRequest;
use App\Modules\Students\Http\Requests\IssueBatchCredentialsRequest;
use App\Modules\Students\Http\Requests\ListStudentImportsRequest;
use App\Modules\Students\Http\Requests\PreviewStudentImportRequest;
use App\Modules\Students\Http\Resources\StudentImportBatchResource;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StudentImportController
{
    public function index(ListStudentImportsRequest $request, ListStudentImportsAction $action): JsonResponse
    {
        /** @var Authenticatable $actor */
        $actor = $request->user();
        $batchId = (string) $request->validated('batch_id');
        $batches = $action->execute($actor, $batchId);

        return response()->json([
            'data' => StudentImportBatchResource::collection($batches)->resolve($request),
            'meta' => [
                'timestamp' => now()->toIso8601String(),
                'total' => $batches->count(),
            ],
            'links' => [
                'self' => url("/api/v1/student-imports?batch_id={$batchId}"),
            ],
        ]);
    }

    public function template(DownloadStudentImportTemplateAction $action): StreamedResponse
    {
        $csv = $action->execute();

        return response()->streamDownload(static function () use ($csv): void {
            echo $csv;
        }, 'student_import_template.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function preview(
        PreviewStudentImportRequest $request,
        PreviewStudentImportAction $action,
        ShowStudentImportAction $showAction,
    ): JsonResponse {
        /** @var Authenticatable $actor */
        $actor = $request->user();
        $actorId = (string) $actor->getAuthIdentifier();
        $file = $request->file('file');
        abort_if($file === null, 422, 'Import file is required.');

        try {
            $batch = $action->execute(
                actor: $actor,
                actorUserId: $actorId,
                batchId: (string) $request->validated('batch_id'),
                file: $file,
            );
        } catch (StudentConflictException $e) {
            return ProblemDetails::response(
                title: 'Import Validation Error',
                detail: $e->getMessage(),
                status: $e->status,
                type: ProblemDetails::type($e->slug),
            );
        }

        $view = $showAction->execute($actor, $batch->id);

        return response()->json([
            'data' => [
                'batch' => new StudentImportBatchResource($view['batch']),
                'rows_preview' => $view['rows_preview'],
            ],
            'meta' => ['timestamp' => now()->toIso8601String()],
            'links' => ['self' => url("/api/v1/student-imports/{$batch->id}")],
        ], Response::HTTP_CREATED);
    }

    public function commit(
        CommitStudentImportRequest $request,
        string $id,
        CommitStudentImportAction $action,
    ): JsonResponse {
        /** @var Authenticatable $actor */
        $actor = $request->user();
        $actorId = (string) $actor->getAuthIdentifier();
        $idempotencyKey = $request->header('Idempotency-Key');

        try {
            $batch = $action->execute(
                actor: $actor,
                actorUserId: $actorId,
                batchId: $id,
                idempotencyKey: is_string($idempotencyKey) ? $idempotencyKey : null,
            );
        } catch (StudentConflictException $e) {
            return ProblemDetails::response(
                title: 'Import Commit Conflict',
                detail: $e->getMessage(),
                status: $e->status,
                type: ProblemDetails::type($e->slug),
            );
        }

        return response()->json([
            'data' => new StudentImportBatchResource($batch),
            'meta' => ['timestamp' => now()->toIso8601String()],
            'links' => ['self' => url("/api/v1/student-imports/{$batch->id}")],
        ], Response::HTTP_ACCEPTED);
    }

    public function show(Request $request, string $id, ShowStudentImportAction $action): JsonResponse
    {
        /** @var Authenticatable $actor */
        $actor = $request->user();
        $view = $action->execute($actor, $id);

        return response()->json([
            'data' => [
                'batch' => new StudentImportBatchResource($view['batch']),
                'rows_preview' => $view['rows_preview'],
            ],
            'meta' => ['timestamp' => now()->toIso8601String()],
            'links' => ['self' => url("/api/v1/student-imports/{$view['batch']->id}")],
        ]);
    }

    public function issueCredentials(
        IssueBatchCredentialsRequest $request,
        string $id,
        IssueBatchCredentialsAction $action,
    ): JsonResponse {
        /** @var Authenticatable $actor */
        $actor = $request->user();
        $actorId = (string) $actor->getAuthIdentifier();
        $reissue = (bool) $request->boolean('reissue', false);
        $ttlRaw = $request->validated('ttl_hours');
        $ttlHours = $ttlRaw !== null ? (int) $ttlRaw : null;

        try {
            $result = $action->execute($actor, $actorId, $id, $reissue, $ttlHours);
        } catch (StudentConflictException $e) {
            return ProblemDetails::response(
                title: 'Credential Issuance Conflict',
                detail: $e->getMessage(),
                status: $e->status,
                type: ProblemDetails::type($e->slug),
            );
        }

        return response()->json([
            'data' => $result,
            'meta' => ['timestamp' => now()->toIso8601String()],
            'links' => ['self' => url("/api/v1/student-imports/{$id}/issue-credentials")],
        ]);
    }
}
