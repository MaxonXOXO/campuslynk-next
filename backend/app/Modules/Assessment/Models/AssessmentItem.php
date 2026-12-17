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
 * @property string $course_offering_id
 * @property string $assessment_component_id
 * @property string $title
 * @property float $max_marks
 * @property array<string, mixed>|null $co_weights_json
 * @property string|null $item_date
 * @property bool $is_published
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read AssessmentComponent $component
 */
class AssessmentItem extends Model
{
    use HasUlids, UsesTenantConnection;

    protected $table = 'assessment_items';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'course_offering_id',
        'assessment_component_id',
        'title',
        'max_marks',
        'co_weights_json',
        'item_date',
        'is_published',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'max_marks' => 'float',
            'co_weights_json' => 'array',
            'is_published' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<AssessmentComponent, $this>
     */
    public function component(): BelongsTo
    {
        return $this->belongsTo(AssessmentComponent::class, 'assessment_component_id');
    }
}
