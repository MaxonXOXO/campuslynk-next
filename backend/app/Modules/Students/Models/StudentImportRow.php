<?php

declare(strict_types=1);

namespace App\Modules\Students\Models;

use App\Core\Tenancy\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $batch_id
 * @property int $row_number
 * @property string $status
 * @property array<string, mixed> $payload
 * @property list<string>|null $warnings
 * @property list<string>|null $errors
 * @property string|null $created_user_id
 * @property string|null $created_student_id
 * @property Carbon|null $credentials_issued_at
 * @property-read StudentImportBatch $batch
 */
class StudentImportRow extends Model
{
    use HasUlids;
    use UsesTenantConnection;

    protected $table = 'student_import_rows';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'batch_id',
        'row_number',
        'status',
        'payload',
        'warnings',
        'errors',
        'created_user_id',
        'created_student_id',
        'credentials_issued_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'row_number' => 'integer',
            'payload' => 'array',
            'warnings' => 'array',
            'errors' => 'array',
            'credentials_issued_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<StudentImportBatch, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(StudentImportBatch::class, 'batch_id');
    }
}
