<?php

declare(strict_types=1);

namespace App\Modules\Students\Models;

use App\Core\Tenancy\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $student_id
 * @property string $batch_id
 * @property int|null $roll_number
 * @property bool $is_active
 * @property Carbon $enrolled_at
 * @property Carbon|null $ended_at
 * @property-read Student $student
 */
class BatchEnrollment extends Model
{
    use HasUlids;
    use UsesTenantConnection;

    protected $table = 'batch_enrollments';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'student_id',
        'batch_id',
        'roll_number',
        'is_active',
        'enrolled_at',
        'ended_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'roll_number' => 'integer',
            'is_active' => 'boolean',
            'enrolled_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Student, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }
}
