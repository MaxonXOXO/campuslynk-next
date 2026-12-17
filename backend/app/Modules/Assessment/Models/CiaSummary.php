<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Models;

use App\Core\Tenancy\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $course_offering_id
 * @property string $student_id
 * @property array<string, float> $component_totals_json
 * @property float $attendance_pct
 * @property float $attendance_marks
 * @property float $total_cia
 * @property float|null $ese_marks
 * @property float|null $total_marks
 * @property bool $is_cia_eligible
 * @property string $pass_status
 * @property string $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CiaSummary extends Model
{
    use HasUlids, UsesTenantConnection;

    protected $table = 'cia_summaries';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'course_offering_id',
        'student_id',
        'component_totals_json',
        'attendance_pct',
        'attendance_marks',
        'total_cia',
        'ese_marks',
        'total_marks',
        'is_cia_eligible',
        'pass_status',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'component_totals_json' => 'array',
            'attendance_pct' => 'float',
            'attendance_marks' => 'float',
            'total_cia' => 'float',
            'ese_marks' => 'float',
            'total_marks' => 'float',
            'is_cia_eligible' => 'boolean',
        ];
    }
}
