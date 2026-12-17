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
 * @property string $assessment_scheme_id
 * @property string|null $parent_id
 * @property string $code
 * @property string $name
 * @property float $weight_max
 * @property string $entry_mode
 * @property array<string, mixed>|null $aggregation_rule_json
 * @property array<int, array<string, mixed>>|null $attendance_slab_json
 * @property array<string, mixed>|null $rubric_schema_json
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read AssessmentScheme $scheme
 */
class AssessmentComponent extends Model
{
    use HasUlids, UsesTenantConnection;

    protected $table = 'assessment_components';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'assessment_scheme_id',
        'parent_id',
        'code',
        'name',
        'weight_max',
        'entry_mode',
        'aggregation_rule_json',
        'attendance_slab_json',
        'rubric_schema_json',
        'sort_order',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'weight_max' => 'float',
            'aggregation_rule_json' => 'array',
            'attendance_slab_json' => 'array',
            'rubric_schema_json' => 'array',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<AssessmentScheme, $this>
     */
    public function scheme(): BelongsTo
    {
        return $this->belongsTo(AssessmentScheme::class, 'assessment_scheme_id');
    }
}
