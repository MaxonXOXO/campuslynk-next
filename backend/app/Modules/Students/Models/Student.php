<?php

declare(strict_types=1);

namespace App\Modules\Students\Models;

use App\Core\Tenancy\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $user_id
 * @property string $home_department_id
 * @property string $admission_number
 * @property string $registration_number
 * @property string|null $sbte_number
 * @property int $admission_year
 * @property string $admission_type
 * @property string|null $quota
 * @property string|null $phone
 * @property Carbon|null $date_of_joining
 * @property Carbon|null $date_of_birth
 * @property string|null $gender
 * @property string|null $guardian_name
 * @property string|null $guardian_relationship
 * @property string|null $guardian_mobile
 * @property string|null $etl_run_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read BatchEnrollment|null $activeEnrollment
 */
class Student extends Model
{
    use HasUlids;
    use UsesTenantConnection;

    protected $table = 'students';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'home_department_id',
        'admission_number',
        'registration_number',
        'sbte_number',
        'admission_year',
        'admission_type',
        'quota',
        'phone',
        'date_of_joining',
        'date_of_birth',
        'gender',
        'guardian_name',
        'guardian_relationship',
        'guardian_mobile',
        'etl_run_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'admission_year' => 'integer',
            'date_of_joining' => 'date',
            'date_of_birth' => 'date',
        ];
    }

    /**
     * @return HasOne<BatchEnrollment, $this>
     */
    public function activeEnrollment(): HasOne
    {
        return $this->hasOne(BatchEnrollment::class, 'student_id')
            ->whereRaw('is_active is true');
    }

    /**
     * @return HasMany<BatchEnrollment, $this>
     */
    public function enrollments(): HasMany
    {
        return $this->hasMany(BatchEnrollment::class, 'student_id');
    }
}
