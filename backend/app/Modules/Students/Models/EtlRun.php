<?php

declare(strict_types=1);

namespace App\Modules\Students\Models;

use App\Core\Tenancy\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $kind
 * @property string $source_tag
 * @property string $status
 * @property int $total_source_rows
 * @property int $created_count
 * @property int $skipped_existing_count
 * @property int $quarantined_count
 * @property int $failed_count
 * @property int $cleared_fields_count
 * @property array<string, mixed>|null $summary
 * @property Carbon $started_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $rolled_back_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class EtlRun extends Model
{
    use HasUlids;
    use UsesTenantConnection;

    protected $table = 'etl_runs';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'kind',
        'source_tag',
        'status',
        'total_source_rows',
        'created_count',
        'skipped_existing_count',
        'quarantined_count',
        'failed_count',
        'cleared_fields_count',
        'summary',
        'started_at',
        'completed_at',
        'rolled_back_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total_source_rows' => 'integer',
            'created_count' => 'integer',
            'skipped_existing_count' => 'integer',
            'quarantined_count' => 'integer',
            'failed_count' => 'integer',
            'cleared_fields_count' => 'integer',
            'summary' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'rolled_back_at' => 'datetime',
        ];
    }
}
