<?php

declare(strict_types=1);

namespace App\Modules\Communication\Models;

use App\Core\Tenancy\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $published_by_user_id
 * @property string|null $department_id
 * @property string|null $batch_id
 * @property string $title
 * @property string $body
 * @property string $category
 * @property string $audience
 * @property bool $is_pinned
 * @property Carbon $published_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Notice extends Model
{
    use HasUlids, UsesTenantConnection;

    protected $table = 'notices';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'published_by_user_id',
        'department_id',
        'batch_id',
        'title',
        'body',
        'category',
        'audience',
        'is_pinned',
        'published_at',
        'expires_at',
    ];

    protected $casts = [
        'is_pinned' => 'boolean',
        'published_at' => 'datetime',
        'expires_at' => 'datetime',
    ];
}
