<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Models;

use App\Core\Tenancy\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $batch_id
 * @property int $semester
 * @property string $status
 * @property string|null $submitted_by_user_id
 * @property Carbon|null $submitted_at
 * @property string|null $approved_by_user_id
 * @property Carbon|null $approved_at
 * @property string|null $remarks
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ConsolidatedCiaApproval extends Model
{
    use HasUlids, UsesTenantConnection;

    protected $table = 'consolidated_cia_approvals';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'batch_id',
        'semester',
        'status',
        'submitted_by_user_id',
        'submitted_at',
        'approved_by_user_id',
        'approved_at',
        'remarks',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'semester' => 'integer',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }
}
