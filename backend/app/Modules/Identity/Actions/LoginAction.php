<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Core\Audit\AuditContext;
use App\Core\Audit\Savepoint;
use App\Core\Tenancy\Models\TenantSetting;
use App\Core\Tenancy\TenantContext;
use App\Modules\Identity\Contracts\AuthenticatesUserContract;
use App\Modules\Identity\Contracts\IssuesTemporaryPasswordContract;
use App\Modules\Identity\Events\LoginFailed;
use App\Modules\Identity\Events\LoginSucceeded;
use App\Modules\Identity\Exceptions\AuthenticationException;
use App\Modules\Identity\Exceptions\LockoutException;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserIdentifier;
use App\Modules\Identity\Services\LoginRateLimiter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class LoginAction implements AuthenticatesUserContract
{
    /**
     * Dummy Argon2id hash for constant-time verification when identifier does not exist.
     */
    protected const DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$bW9ja3NhbHQxMjM0NTY3OA$s5H8wQkP2aJ7vB4eN9rL1tX3zC6uI8mO5yV0pT2rE4w';

    public function __construct(
        protected TenantContext $tenantContext,
        protected LoginRateLimiter $rateLimiter,
        protected AuditContext $auditContext,
        protected IssuesTemporaryPasswordContract $temporaryPasswordIssuer,
    ) {}

    /**
     * Authenticate a user by identifier and password.
     *
     * @return array{
     *     token: string,
     *     token_type: string,
     *     expires_at: string,
     *     must_change_password: bool,
     *     user: User
     * }
     *
     * @throws AuthenticationException
     * @throws LockoutException
     */
    public function execute(
        string $identifier,
        string $password,
        string $deviceName,
        string $client,
        string $ip,
        ?string $userAgent = null
    ): array {
        $tenant = $this->tenantContext->tenant();
        $trimmedIdentifier = trim($identifier);

        // 1. Check rate limiting per tenant + identifier + IP (cache-only; no writes to users)
        if ($this->rateLimiter->tooManyAttempts($tenant->id, $trimmedIdentifier, $ip)) {
            $seconds = $this->rateLimiter->availableIn($tenant->id, $trimmedIdentifier, $ip);

            throw new LockoutException($seconds);
        }

        // 2. Query user from unified user_identifiers table
        /** @var User|null $user */
        $user = $this->resolveUser($trimmedIdentifier);

        // 3. Constant-time Argon2id password verification
        $passwordValid = false;
        if ($user !== null) {
            if ($user->must_change_password) {
                $passwordValid = $this->verifyPassword($this->temporaryPasswordIssuer->normalise($password), $user->password)
                    || $this->verifyPassword($password, $user->password);
            } else {
                $passwordValid = $this->verifyPassword($password, $user->password);
            }
        } else {
            Hash::check($password, self::DUMMY_HASH);
        }

        $tempPasswordExpired = $user !== null
            && $user->must_change_password
            && $user->temporary_password_expires_at !== null
            && $user->temporary_password_expires_at->isPast();

        // 4. Validate credentials, temporary password expiry, and account status
        //    (all failures return the identical generic 401 error to avoid enumeration; lockout is cache-only)
        if ($user === null || ! $passwordValid || ! $user->isActive() || $tempPasswordExpired) {
            $this->rateLimiter->hit($tenant->id, $trimmedIdentifier, $ip);

            $failureReason = $user === null
                ? 'unknown_user'
                : (! $passwordValid
                    ? 'wrong_password'
                    : ($tempPasswordExpired ? 'temp_password_expired' : 'inactive_status'));

            LoginFailed::dispatch(
                LoginFailed::maskIdentifier($trimmedIdentifier),
                $ip,
                $failureReason,
                $tenant->slug
            );

            throw new AuthenticationException('Invalid credentials provided.');
        }

        // 5. Successful login: clear throttle attempts and set actor before writing
        $this->rateLimiter->clear($tenant->id, $trimmedIdentifier, $ip);
        $this->auditContext->setActor($user->id);

        // 6. Token lifetime per client type (ADR-0011 with tenant_settings override)
        $expiresAt = $this->resolveTokenExpiresAt($client);

        // 7. Token abilities: if must_change_password is true, restrict to password:change and auth:logout
        $abilities = $user->must_change_password
            ? ['password:change', 'auth:logout']
            : ['*'];

        $truncatedUserAgent = $userAgent !== null && trim($userAgent) !== ''
            ? mb_substr(trim($userAgent), 0, 512)
            : null;

        $newAccessToken = DB::connection('tenant')->transaction(function () use (
            $user,
            $password,
            $deviceName,
            $abilities,
            $expiresAt,
            $truncatedUserAgent,
            $ip
        ) {
            $token = $user->createToken($deviceName, $abilities, $expiresAt);

            $token->accessToken->forceFill([
                'user_agent' => $truncatedUserAgent,
                'ip_address' => $ip !== '' ? mb_substr($ip, 0, 45) : null,
            ])->save();

            // 8. Update last login timestamp, clear locked_until, and upgrade legacy bcrypt hashes to Argon2id
            $updates = [
                'last_login_at' => Carbon::now(),
                'locked_until' => null,
            ];
            if (str_starts_with($user->password, '$2')) {
                $updates['password'] = Hash::make($password);
            }
            $user->forceFill($updates)->save();

            return $token;
        });

        LoginSucceeded::dispatch($user, $client, $ip, $tenant->slug);

        return [
            'token' => $newAccessToken->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $expiresAt->toIso8601String(),
            'must_change_password' => $user->must_change_password,
            'user' => $user,
        ];
    }

    /**
     * Verify a plaintext password against either Argon2id or a legacy bcrypt ($2*) hash.
     */
    private function verifyPassword(string $plain, string $storedHash): bool
    {
        if (str_starts_with($storedHash, '$2')) {
            return Hash::driver('bcrypt')->check($plain, $storedHash);
        }

        return Hash::check($plain, $storedHash);
    }

    /**
     * Resolve user from the unified user_identifiers table without guessing.
     */
    protected function resolveUser(string $identifier): ?User
    {
        $normalised = UserIdentifier::normalise($identifier);

        /** @var UserIdentifier|null $record */
        $record = UserIdentifier::with('user')
            ->where('value_normalised', $normalised)
            ->first();

        return $record?->user;
    }

    /**
     * Resolve personal access token expiration based on client type and tenant_settings.
     */
    protected function resolveTokenExpiresAt(string $client): Carbon
    {
        if ($client === 'mobile') {
            $defaultDays = 30;
            $days = Savepoint::attempt(static function () use ($defaultDays): int {
                /** @var TenantSetting|null $setting */
                $setting = TenantSetting::where('key', 'auth.token_lifetime_mobile_days')->first();
                if ($setting !== null && is_array($setting->value)) {
                    return (int) ($setting->value['days'] ?? $setting->value['value'] ?? $defaultDays);
                }
                if ($setting !== null && is_numeric($setting->value)) {
                    return (int) $setting->value;
                }

                return $defaultDays;
            }, $defaultDays);

            return Carbon::now()->addDays($days);
        }

        // Web client
        $defaultHours = 12;
        $hours = Savepoint::attempt(static function () use ($defaultHours): int {
            /** @var TenantSetting|null $setting */
            $setting = TenantSetting::where('key', 'auth.token_lifetime_web_hours')->first();
            if ($setting !== null && is_array($setting->value)) {
                return (int) ($setting->value['hours'] ?? $setting->value['value'] ?? $defaultHours);
            }
            if ($setting !== null && is_numeric($setting->value)) {
                return (int) $setting->value;
            }

            return $defaultHours;
        }, $defaultHours);

        return Carbon::now()->addHours($hours);
    }
}
