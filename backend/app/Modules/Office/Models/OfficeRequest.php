<?php

declare(strict_types=1);

namespace App\Modules\Office\Models;

use App\Core\Tenancy\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string|null $student_id
 * @property string $requested_by_user_id
 * @property string $request_type
 * @property string $purpose
 * @property string $status
 * @property string|null $serial_number
 * @property string|null $handled_by_user_id
 * @property Carbon|null $handled_at
 * @property string|null $remarks
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class OfficeRequest extends Model
{
    use HasUlids, UsesTenantConnection;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'student_id',
        'requested_by_user_id',
        'request_type',
        'purpose',
        'status',
        'serial_number',
        'handled_by_user_id',
        'handled_at',
        'remarks',
    ];

    protected $casts = [
        'handled_at' => 'datetime',
    ];
}
