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
 * @property string $course_offering_id
 * @property string $staff_user_id
 * @property string|null $sub_batch_id
 * @property string $role
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CourseAssignment extends Model
{
    use HasUlids;
    use UsesTenantConnection;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'course_assignments';

    protected $fillable = [
        'course_offering_id',
        'staff_user_id',
        'sub_batch_id',
        'role',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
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
