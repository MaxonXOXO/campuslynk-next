<?php

declare(strict_types=1);

namespace App\Modules\Leave\Models;

use App\Core\Tenancy\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $staff_user_id
 * @property string $duty_date
 * @property float $earned_days
 * @property float $used_days
 * @property string $valid_until
 * @property string $reason
 * @property string $credited_by_user_id
 * @property string $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class StaffCclCredit extends Model
{
    use HasUlids, UsesTenantConnection;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'staff_user_id',
        'duty_date',
        'earned_days',
        'used_days',
        'valid_until',
        'reason',
        'credited_by_user_id',
        'status',
    ];

    protected $casts = [
        'earned_days' => 'decimal:1',
        'used_days' => 'decimal:1',
    ];
}
