<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Core\Tenancy\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $course_offering_id
 * @property string $batch_id
 * @property string|null $sub_batch_id
 * @property string $recorded_by_user_id
 * @property Carbon $session_date
 * @property int $period_number
 * @property string|null $topics_covered
 * @property string $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, AttendanceRecord> $records
 */
class AttendanceSession extends Model
{
    use HasUlids;
    use UsesTenantConnection;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'attendance_sessions';

    protected $fillable = [
        'course_offering_id',
        'batch_id',
        'sub_batch_id',
        'recorded_by_user_id',
        'session_date',
        'period_number',
        'topics_covered',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'session_date' => 'date',
            'period_number' => 'integer',
        ];
    }

    /**
     * @return HasMany<AttendanceRecord, $this>
     */
    public function records(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class, 'attendance_session_id');
    }
}
