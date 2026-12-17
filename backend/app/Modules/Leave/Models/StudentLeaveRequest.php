<?php

declare(strict_types=1);

namespace App\Modules\Leave\Models;

use App\Core\Tenancy\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $student_id
 * @property string $batch_id
 * @property string $from_date
 * @property string $to_date
 * @property string $reason
 * @property string $status
 * @property string|null $reviewed_by_user_id
 * @property string|null $reviewer_remarks
 * @property string|null $reviewed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class StudentLeaveRequest extends Model
{
    use HasUlids, UsesTenantConnection;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'student_id',
        'batch_id',
        'from_date',
        'to_date',
        'reason',
        'status',
        'reviewed_by_user_id',
        'reviewer_remarks',
        'reviewed_at',
    ];
}
