<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

final class AuditPropertyRedactor
{
    /** @var list<string> */
    private const SENSITIVE_KEY_FRAGMENTS = [
        'password',
        'token',
        'secret',
        'hash',
        'authorization',
        'cookie',
        'credential',
        'passcode',
        'otp',
    ];

    /** @var list<string> */
    private const FULL_MASK_PII_KEYS = [
        'dob',
        'date_of_birth',
    ];

    /** @var list<string> */
    private const LAST4_MASK_PII_KEYS = [
        'guardian_mobile',
        'guardian_phone',
        'phone',
        'mobile',
    ];

    /**
     * Recursively redact sensitive keys in audit properties (used on both write and read).
     *
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    public static function redact(array $properties, bool $maskSensitivePii = false): array
    {
        $sanitized = [];

        foreach ($properties as $key => $value) {
            $keyStr = (string) $key;
            if (self::isSensitiveKey($keyStr)) {
                $sanitized[$keyStr] = '[REDACTED]';

                continue;
            }

            if ($maskSensitivePii && self::isFullMaskPiiKey($keyStr)) {
                $sanitized[$keyStr] = '[REDACTED]';

                continue;
            }

            if ($maskSensitivePii && self::isLast4MaskPiiKey($keyStr)) {
                $sanitized[$keyStr] = self::maskLast4($value);

                continue;
            }

            if (is_array($value)) {
                /** @var array<string, mixed> $nested */
                $nested = $value;
                $sanitized[$keyStr] = self::redact($nested, $maskSensitivePii);
            } else {
                $sanitized[$keyStr] = $value;
            }
        }

        return $sanitized;
    }

    private static function isSensitiveKey(string $key): bool
    {
        $lower = strtolower($key);
        foreach (self::SENSITIVE_KEY_FRAGMENTS as $fragment) {
            if (str_contains($lower, $fragment)) {
                return true;
            }
        }

        return false;
    }

    private static function isFullMaskPiiKey(string $key): bool
    {
        return in_array(strtolower($key), self::FULL_MASK_PII_KEYS, true);
    }

    private static function isLast4MaskPiiKey(string $key): bool
    {
        return in_array(strtolower($key), self::LAST4_MASK_PII_KEYS, true);
    }

    private static function maskLast4(mixed $value): string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return '[REDACTED]';
        }

        $str = trim((string) $value);
        if (mb_strlen($str) <= 4) {
            return '[REDACTED]';
        }

        return str_repeat('*', mb_strlen($str) - 4).mb_substr($str, -4);
    }
}
