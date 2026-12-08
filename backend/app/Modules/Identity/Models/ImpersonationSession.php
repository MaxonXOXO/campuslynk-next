<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use App\Core\Tenancy\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $admin_user_id
 * @property string $target_user_id
 * @property string|null $ticket
 * @property string $reason
 * @property Carbon $started_at
 * @property Carbon $expires_at
 * @property Carbon|null $ended_at
 * @property string|null $ended_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ImpersonationSession extends Model
{
    use HasUlids;
    use UsesTenantConnection;

    protected $table = 'impersonation_sessions';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'admin_user_id',
        'target_user_id',
        'ticket',
        'reason',
        'started_at',
        'expires_at',
        'ended_at',
        'ended_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'expires_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }
}
