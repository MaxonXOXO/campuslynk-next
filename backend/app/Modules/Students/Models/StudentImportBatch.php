<?php

declare(strict_types=1);

namespace App\Modules\Students\Models;

use App\Core\Tenancy\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string|null $uploaded_by_user_id
 * @property string $batch_id
 * @property string $source
 * @property string|null $source_key
 * @property string $filename
 * @property string $file_hash
 * @property string|null $idempotency_key
 * @property string $status
 * @property int $total_rows
 * @property int $valid_rows
 * @property int $warning_rows
 * @property int $invalid_rows
 * @property int $duplicate_rows
 * @property int $created_count
 * @property int $skipped_duplicate_count
 * @property int $failed_count
 * @property list<array<string, mixed>>|null $error_summary
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $credentials_issuing_at
 * @property Carbon|null $credentials_issued_at
 * @property string|null $credentials_issued_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class StudentImportBatch extends Model
{
    use HasUlids;
    use UsesTenantConnection;

    protected $table = 'student_import_batches';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'uploaded_by_user_id',
        'batch_id',
        'source',
        'source_key',
        'filename',
        'file_hash',
        'idempotency_key',
        'status',
        'total_rows',
        'valid_rows',
        'warning_rows',
        'invalid_rows',
        'duplicate_rows',
        'created_count',
        'skipped_duplicate_count',
        'failed_count',
        'error_summary',
        'started_at',
        'completed_at',
        'credentials_issuing_at',
        'credentials_issued_at',
        'credentials_issued_by_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total_rows' => 'integer',
            'valid_rows' => 'integer',
            'warning_rows' => 'integer',
            'invalid_rows' => 'integer',
            'duplicate_rows' => 'integer',
            'created_count' => 'integer',
            'skipped_duplicate_count' => 'integer',
            'failed_count' => 'integer',
            'error_summary' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'credentials_issuing_at' => 'datetime',
            'credentials_issued_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<StudentImportRow, $this>
     */
    public function rows(): HasMany
    {
        return $this->hasMany(StudentImportRow::class, 'batch_id');
    }
}
