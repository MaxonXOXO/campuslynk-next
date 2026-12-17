<?php

declare(strict_types=1);

namespace App\Modules\Leave\Models;

use App\Core\Tenancy\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $leave_code
 * @property string $staff_user_id
 * @property string $department_id
 * @property string $funding_stream
 * @property string $leave_type
 * @property string $from_date
 * @property string $to_date
 * @property string $session_type
 * @property float $total_days
 * @property string $reason
 * @property array<int, array<string, mixed>>|null $work_arrangement
 * @property string $overall_status
 * @property string $hod_status
 * @property string|null $hod_user_id
 * @property string|null $hod_remarks
 * @property string|null $hod_acted_at
 * @property string $final_approver_role
 * @property string $final_status
 * @property string|null $final_approver_user_id
 * @property string|null $final_remarks
 * @property string|null $final_acted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class StaffLeaveRequest extends Model
{
    use HasUlids, UsesTenantConnection;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'leave_code',
        'staff_user_id',
        'department_id',
        'funding_stream',
        'leave_type',
        'from_date',
        'to_date',
        'session_type',
        'total_days',
        'reason',
        'work_arrangement',
        'overall_status',
        'hod_status',
        'hod_user_id',
        'hod_remarks',
        'hod_acted_at',
        'final_approver_role',
        'final_status',
        'final_approver_user_id',
        'final_remarks',
        'final_acted_at',
    ];

    protected $casts = [
        'work_arrangement' => 'array',
        'total_days' => 'decimal:1',
        'hod_acted_at' => 'datetime',
        'final_acted_at' => 'datetime',
    ];
}
