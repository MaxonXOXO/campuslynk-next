<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use App\Core\Audit\Contracts\ImpersonationTokenContract;
use App\Core\Tenancy\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

/**
 * @property string $id
 * @property string $tokenable_type
 * @property string $tokenable_id
 * @property string|null $impersonator_user_id
 * @property string|null $impersonation_session_id
 * @property string $name
 * @property string $token
 * @property array<int, string>|null $abilities
 * @property string|null $user_agent
 * @property string|null $ip_address
 * @property Carbon|null $last_used_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PersonalAccessToken extends SanctumPersonalAccessToken implements ImpersonationTokenContract
{
    use HasUlids;
    use UsesTenantConnection;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'personal_access_tokens';

    /**
     * Indicates if the IDs are auto-incrementing.
     *
     * @var bool
     */
    public $incrementing = false;

    /**
     * The "type" of the primary key ID.
     *
     * @var string
     */
    protected $keyType = 'string';

    public function isImpersonation(): bool
    {
        $abilities = $this->abilities ?? [];

        return in_array('impersonation:read_only', $abilities, true)
            || $this->impersonator_user_id !== null
            || $this->impersonation_session_id !== null;
    }

    public function impersonatorUserId(): ?string
    {
        $value = $this->impersonator_user_id;

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function impersonationSessionId(): ?string
    {
        $value = $this->impersonation_session_id;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Null- and TransientToken-safe impersonation resolver.
     *
     * @return array{
     *     is_impersonation: bool,
     *     impersonator_user_id: string|null,
     *     impersonation_session_id: string|null
     * }
     */
    public static function resolveImpersonation(mixed $token): array
    {
        if (! $token instanceof self) {
            return [
                'is_impersonation' => false,
                'impersonator_user_id' => null,
                'impersonation_session_id' => null,
            ];
        }

        return [
            'is_impersonation' => $token->isImpersonation(),
            'impersonator_user_id' => $token->impersonatorUserId(),
            'impersonation_session_id' => $token->impersonationSessionId(),
        ];
    }
}
