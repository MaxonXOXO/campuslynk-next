<?php

declare(strict_types=1);

namespace App\Modules\Students\Actions;

use App\Modules\Students\Models\StudentImportBatch;
use App\Modules\Students\Models\StudentImportRow;
use App\Modules\Students\Services\StudentScopeAuthorizer;
use Illuminate\Contracts\Auth\Authenticatable;

final class ShowStudentImportAction
{
    public function __construct(
        private readonly StudentScopeAuthorizer $authorizer,
    ) {}

    /**
     * @return array{batch: StudentImportBatch, rows_preview: list<array<string, mixed>>}
     */
    public function execute(Authenticatable $actor, string $importBatchId): array
    {
        /** @var StudentImportBatch $batch */
        $batch = StudentImportBatch::query()->findOrFail($importBatchId);
        $this->authorizer->authorizeBatch($actor, $batch->batch_id, 'students.student.import');

        $rows = array_values(
            StudentImportRow::query()
                ->where('batch_id', $batch->id)
                ->orderBy('row_number')
                ->limit(200)
                ->get()
                ->map(static fn (StudentImportRow $r): array => [
                    'row_number' => $r->row_number,
                    'status' => $r->status,
                    'payload' => $r->payload,
                    'warnings' => $r->warnings ?? [],
                    'errors' => $r->errors ?? [],
                ])
                ->all()
        );

        return [
            'batch' => $batch,
            'rows_preview' => $rows,
        ];
    }
}
