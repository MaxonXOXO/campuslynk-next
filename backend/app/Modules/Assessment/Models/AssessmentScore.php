<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Models;

use App\Core\Tenancy\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $assessment_item_id
 * @property string $student_id
 * @property float $marks_obtained
 * @property array<string, mixed>|null $rubric_breakdown_json
 * @property bool $is_absent
 * @property string $entered_by_user_id
 * @property Carbon|null $locked_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read AssessmentItem $item
 */
class AssessmentScore extends Model
{
    use HasUlids, UsesTenantConnection;

    protected $table = 'assessment_scores';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'assessment_item_id',
        'student_id',
        'marks_obtained',
        'rubric_breakdown_json',
        'is_absent',
        'entered_by_user_id',
        'locked_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'marks_obtained' => 'float',
            'rubric_breakdown_json' => 'array',
            'is_absent' => 'boolean',
            'locked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<AssessmentItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(AssessmentItem::class, 'assessment_item_id');
    }
}
