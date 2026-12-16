<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Core\Audit\Savepoint;
use App\Core\Tenancy\Models\TenantSetting;
use App\Modules\Identity\Contracts\IssuesTemporaryPasswordContract;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

final class TemporaryPasswordIssuer implements IssuesTemporaryPasswordContract
{
    private const DEFAULT_TTL_HOURS = 48;

    /**
     * Unambiguous uppercase + digit alphabet (excludes 0/O, 1/I/L, 5/S, 2/Z, 8/B and all symbols).
     */
    public const string READABLE_ALPHABET = 'ACDEFGHJKMNPQRTUVWXY34679';

    public const int READABLE_LENGTH = 12;

    public const int READABLE_GROUP_SIZE = 4;

    public function generatePassword(): string
    {
        $maxIndex = strlen(self::READABLE_ALPHABET) - 1;
        $chars = [];

        for ($i = 0; $i < self::READABLE_LENGTH; $i++) {
            $chars[] = self::READABLE_ALPHABET[random_int(0, $maxIndex)];
        }

        return implode('-', str_split(implode('', $chars), self::READABLE_GROUP_SIZE));
    }

    public function normalise(string $password): string
    {
        return strtoupper((string) preg_replace('/[\s-]+/', '', $password));
    }

    public const int MIN_CUSTOM_TTL_HOURS = 24;

    public const int MAX_CUSTOM_TTL_HOURS = 336;

    public function resolveExpiresAt(?int $ttlHours = null): Carbon
    {
        if ($ttlHours !== null) {
            if ($ttlHours < self::MIN_CUSTOM_TTL_HOURS || $ttlHours > self::MAX_CUSTOM_TTL_HOURS) {
                throw new \InvalidArgumentException(sprintf(
                    'Custom temporary password TTL must be between %d and %d hours.',
                    self::MIN_CUSTOM_TTL_HOURS,
                    self::MAX_CUSTOM_TTL_HOURS,
                ));
            }

            return Carbon::now()->addHours($ttlHours);
        }

        $ttlHours = Savepoint::attempt(static function (): int {
            /** @var TenantSetting|null $setting */
            $setting = TenantSetting::where('key', 'auth.temp_password_ttl_hours')->first();
            if ($setting !== null) {
                $raw = is_array($setting->value)
                    ? ($setting->value['hours'] ?? $setting->value['value'] ?? null)
                    : $setting->value;

                if (is_numeric($raw)) {
                    $parsed = (int) $raw;
                    if ($parsed >= 1 && $parsed <= 720) {
                        return $parsed;
                    }
                }
            }

            return self::DEFAULT_TTL_HOURS;
        }, self::DEFAULT_TTL_HOURS);

        return Carbon::now()->addHours($ttlHours);
    }

    public function issue(User $user, ?string $explicitPassword = null, ?int $ttlHours = null): TemporaryPasswordResult
    {
        $wasGenerated = $explicitPassword === null || $explicitPassword === '';
        $display = $wasGenerated ? $this->generatePassword() : $explicitPassword;
        $toHash = $wasGenerated ? $this->normalise($display) : $display;
        $expiresAt = $this->resolveExpiresAt($ttlHours);

        $user->forceFill([
            'password' => Hash::make($toHash),
            'must_change_password' => true,
            'temporary_password_expires_at' => $expiresAt,
        ])->save();

        return new TemporaryPasswordResult(
            user: $user,
            temporaryPassword: $display,
            expiresAt: $expiresAt,
            wasGenerated: $wasGenerated,
        );
    }
}
