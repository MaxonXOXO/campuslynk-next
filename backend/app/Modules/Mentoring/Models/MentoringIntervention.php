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
 * @property string $initiated_by_user_id
 * @property int $semester
 * @property string $risk_category
 * @property string $severity
 * @property string $description
 * @property string|null $action_taken
 * @property string $status
 * @property Carbon|null $closed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class MentoringIntervention extends Model
{
    use HasUlids, UsesTenantConnection;

    protected $table = 'mentoring_interventions';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'student_id',
        'initiated_by_user_id',
        'semester',
        'risk_category',
        'severity',
        'description',
        'action_taken',
        'status',
        'closed_at',
    ];

    protected $casts = [
        'semester' => 'integer',
        'closed_at' => 'datetime',
    ];
}
