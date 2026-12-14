<?php

declare(strict_types=1);

namespace App\Modules\Students\Http\Resources;

use App\Modules\Students\Models\StudentImportBatch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin StudentImportBatch
 */
class StudentImportBatchResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isIssuing = $this->credentials_issuing_at !== null
            && $this->credentials_issuing_at->greaterThan(now()->subMinutes(5));

        $issuedRowsCount = (int) ($this->getAttribute('issued_credentials_rows_count') ?? 0);

        $credentialsStatus = match (true) {
            $isIssuing => 'in_progress',
            $this->credentials_issued_at !== null => 'issued',
            $issuedRowsCount > 0 => 'partial',
            default => 'not_issued',
        };

        return [
            'id' => $this->id,
            'batch_id' => $this->batch_id,
            'source' => $this->source ?? 'upload',
            'source_key' => $this->source_key,
            'uploaded_by_user_id' => $this->uploaded_by_user_id,
            'filename' => $this->filename,
            'status' => $this->status,
            'total_rows' => $this->total_rows,
            'valid_rows' => $this->valid_rows,
            'warning_rows' => $this->warning_rows,
            'invalid_rows' => $this->invalid_rows,
            'duplicate_rows' => $this->duplicate_rows,
            'created_count' => $this->created_count,
            'skipped_duplicate_count' => $this->skipped_duplicate_count,
            'failed_count' => $this->failed_count,
            'error_summary' => $this->error_summary ?? [],
            'credentials_status' => $credentialsStatus,
            'credentials_issuing_at' => $this->credentials_issuing_at?->toIso8601String(),
            'credentials_issued_at' => $this->credentials_issued_at?->toIso8601String(),
            'credentials_issued_by_user_id' => $this->credentials_issued_by_user_id,
            'started_at' => $this->started_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
