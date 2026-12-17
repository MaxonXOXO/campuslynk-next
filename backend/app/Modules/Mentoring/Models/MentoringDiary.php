<?php

declare(strict_types=1);

namespace App\Modules\Mentoring\Models;

use App\Core\Tenancy\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $student_id
 * @property string $mentor_user_id
 * @property int $semester
 * @property string $meeting_date
 * @property string $meeting_mode
 * @property string $discussion_category
 * @property string $summary_notes
 * @property string|null $action_plan
 * @property bool $is_confidential
 * @property string $entry_source
 * @property string $approval_status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class MentoringDiary extends Model
{
    use HasUlids, UsesTenantConnection;

    protected $table = 'mentoring_diaries';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'student_id',
        'mentor_user_id',
        'semester',
        'meeting_date',
        'meeting_mode',
        'discussion_category',
        'summary_notes',
        'action_plan',
        'is_confidential',
        'entry_source',
        'approval_status',
    ];

    protected $casts = [
        'semester' => 'integer',
        'meeting_date' => 'date',
        'is_confidential' => 'boolean',
    ];
}
