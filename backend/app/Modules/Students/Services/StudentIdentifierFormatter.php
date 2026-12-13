<?php

declare(strict_types=1);

namespace App\Modules\Students\Services;

final class StudentIdentifierFormatter
{
    /**
     * Derive registration_number from batch start_year, department_code, admission_number, and admission_type.
     *
     * Formula: {YY}{DEPT_CODE}{admClean}{L if let}
     * where YY = last 2 digits of batch start_year, and admClean = prefix before first '/'.
     */
    public function deriveRegistrationNumber(
        int $batchStartYear,
        string $departmentCode,
        string $admissionNumber,
        string $admissionType,
    ): string {
        $yy = substr(str_pad((string) $batchStartYear, 4, '0', STR_PAD_LEFT), -2);
        $dept = strtoupper(trim($departmentCode));
        $trimmedAdm = trim($admissionNumber);
        $slashPos = strpos($trimmedAdm, '/');
        $admClean = strtoupper(trim($slashPos === false ? $trimmedAdm : substr($trimmedAdm, 0, $slashPos)));
        $suffix = strtolower($admissionType) === 'let' ? 'L' : '';

        return "{$yy}{$dept}{$admClean}{$suffix}";
    }

    /**
     * Normalise a phone / guardian mobile number.
     * Returns ['value' => ?string, 'warning' => ?string].
     * Malformed numbers are cleared to null with a warning (never an error).
     *
     * @return array{value: ?string, warning: ?string}
     */
    public function normalisePhone(?string $raw, string $fieldLabel = 'phone'): array
    {
        if ($raw === null || trim($raw) === '') {
            return ['value' => null, 'warning' => null];
        }

        $trimmed = trim($raw);
        $digits = (string) preg_replace('/[\s\-\.\(\)]+/', '', $trimmed);

        if (preg_match('/^\+91([0-9]{10})$/', $digits, $matches)) {
            return [
                'value' => $matches[1],
                'warning' => "{$fieldLabel} [{$trimmed}] normalised to [{$matches[1]}].",
            ];
        }

        if (preg_match('/^0([0-9]{10})$/', $digits, $matches)) {
            return [
                'value' => $matches[1],
                'warning' => "{$fieldLabel} [{$trimmed}] normalised to [{$matches[1]}].",
            ];
        }

        if (preg_match('/^[0-9]{10}$/', $digits)) {
            $warning = $digits !== $trimmed
                ? "{$fieldLabel} [{$trimmed}] normalised to [{$digits}]."
                : null;

            return ['value' => $digits, 'warning' => $warning];
        }

        return [
            'value' => null,
            'warning' => "Malformed {$fieldLabel} [{$trimmed}] cleared to NULL.",
        ];
    }

    public function isSyntheticEmail(?string $email): bool
    {
        if ($email === null || trim($email) === '') {
            return false;
        }

        return str_ends_with(strtolower(trim($email)), '@carmelpoly.in');
    }
}
