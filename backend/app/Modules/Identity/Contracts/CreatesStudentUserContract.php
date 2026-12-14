<?php

declare(strict_types=1);

namespace App\Modules\Identity\Contracts;

use App\Modules\Identity\Models\User;

interface CreatesStudentUserContract
{
    /**
     * Create a student user account without a usable password and sync all login identifiers.
     */
    public function create(
        string $name,
        ?string $email,
        string $admissionNumber,
        string $registrationNumber,
        ?string $sbteNumber = null,
        string $status = 'active',
        ?string $statusReason = null,
    ): User;

    /**
     * Single write path for synchronising a student user's email and academic identifiers.
     */
    public function syncIdentifiers(
        string $userId,
        ?string $email,
        string $admissionNumber,
        string $registrationNumber,
        ?string $sbteNumber = null,
    ): void;

    /**
     * Return any normalised identifier values that already exist in user_identifiers.
     *
     * @param  list<string>  $normalisedValues
     * @return list<string>
     */
    public function findExistingIdentifierValues(array $normalisedValues): array;

    /**
     * Whether a student user is eligible for first-time credential issuance (never logged in).
     */
    public function isEligibleForCredentialIssue(string $userId): bool;

    /**
     * Issue a new temporary password for an existing student user without exposing Identity models.
     *
     * @return array{temporary_password: string, expires_at: string}
     */
    public function issueTemporaryPassword(string $userId, ?int $ttlHours = null): array;

    /**
     * Delete an unactivated student user and all of their identifiers.
     * Refuses if the student has ever logged in, had credentials issued, or changed their password.
     */
    public function deleteUnactivatedStudentUser(string $userId): void;
}
