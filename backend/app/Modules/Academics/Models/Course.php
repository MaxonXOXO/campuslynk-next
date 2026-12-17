<?php

declare(strict_types=1);

namespace App\Modules\Academics\Models;

use App\Core\Tenancy\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $regulation_id
 * @property string $department_id
 * @property string $code
 * @property string $name
 * @property string|null $short_name
 * @property string $course_type
 * @property int $semester
 * @property float $credits
 * @property int $hours_per_week
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Course extends Model
{
    use HasUlids;
    use UsesTenantConnection;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'courses';

    protected $fillable = [
        'regulation_id',
        'department_id',
        'code',
        'name',
        'short_name',
        'course_type',
        'semester',
        'credits',
        'hours_per_week',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'semester' => 'integer',
            'credits' => 'decimal:1',
            'hours_per_week' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<CourseOffering, $this>
     */
    public function offerings(): HasMany
    {
        return $this->hasMany(CourseOffering::class, 'course_id');
    }
}
