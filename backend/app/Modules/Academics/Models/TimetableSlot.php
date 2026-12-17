<?php

declare(strict_types=1);

namespace App\Modules\Academics\Models;

use App\Core\Tenancy\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $academic_year_id
 * @property string $batch_id
 * @property string|null $sub_batch_id
 * @property string $course_offering_id
 * @property string|null $staff_user_id
 * @property int $day_of_week
 * @property int $period_number
 * @property string $start_time
 * @property string $end_time
 * @property string|null $room
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read CourseOffering|null $courseOffering
 */
class TimetableSlot extends Model
{
    use HasUlids;
    use UsesTenantConnection;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'timetable_slots';

    protected $fillable = [
        'academic_year_id',
        'batch_id',
        'sub_batch_id',
        'course_offering_id',
        'staff_user_id',
        'day_of_week',
        'period_number',
        'start_time',
        'end_time',
        'room',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'day_of_week' => 'integer',
            'period_number' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<CourseOffering, $this>
     */
    public function courseOffering(): BelongsTo
    {
        return $this->belongsTo(CourseOffering::class, 'course_offering_id');
    }
}
