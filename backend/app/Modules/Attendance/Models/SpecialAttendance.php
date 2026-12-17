<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Core\Tenancy\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $student_id
 * @property string $batch_id
 * @property int $semester
 * @property Carbon $duty_date
 * @property string $duty_type
 * @property int $credited_hours
 * @property string $reason
 * @property string|null $reference_no
 * @property string $approved_by_user_id
 * @property string $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SpecialAttendance extends Model
{
    use HasUlids;
    use UsesTenantConnection;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'special_attendances';

    protected $fillable = [
        'student_id',
        'batch_id',
        'semester',
        'duty_date',
        'duty_type',
        'credited_hours',
        'reason',
        'reference_no',
        'approved_by_user_id',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'semester' => 'integer',
            'duty_date' => 'date',
            'credited_hours' => 'integer',
        ];
    }
}
