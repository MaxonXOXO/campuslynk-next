<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Models;

use App\Core\Tenancy\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $regulation_id
 * @property string $code
 * @property string $name
 * @property string $course_type
 * @property float $max_cia
 * @property float $max_ese
 * @property float $max_total
 * @property array<string, mixed> $pass_rules_json
 * @property array<string, mixed> $rounding_rule_json
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, AssessmentComponent> $components
 */
class AssessmentScheme extends Model
{
    use HasUlids, UsesTenantConnection;

    protected $table = 'assessment_schemes';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'regulation_id',
        'code',
        'name',
        'course_type',
        'max_cia',
        'max_ese',
        'max_total',
        'pass_rules_json',
        'rounding_rule_json',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'max_cia' => 'float',
            'max_ese' => 'float',
            'max_total' => 'float',
            'pass_rules_json' => 'array',
            'rounding_rule_json' => 'array',
        ];
    }

    /**
     * @return HasMany<AssessmentComponent, $this>
     */
    public function components(): HasMany
    {
        return $this->hasMany(AssessmentComponent::class, 'assessment_scheme_id');
    }
}
