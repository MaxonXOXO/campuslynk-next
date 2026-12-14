<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Contracts\CreatesStudentUserContract;
use App\Modules\Identity\Contracts\IssuesTemporaryPasswordContract;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserIdentifier;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class CreatesStudentUserService implements CreatesStudentUserContract
{
    public function __construct(
        private readonly IssuesTemporaryPasswordContract $temporaryPasswordIssuer,
    ) {}

    public function create(
        string $name,
        ?string $email,
        string $admissionNumber,
        string $registrationNumber,
        ?string $sbteNumber = null,
        string $status = 'active',
        ?string $statusReason = null,
    ): User {
        if (! in_array($status, ['active', 'suspended'], true)) {
            throw new \InvalidArgumentException("Unsupported student user status [{$status}].");
        }

        /** @var User $user */
        $user = User::create([
            'type' => 'student',
            'name' => $name,
            'email' => $email,
            'registration_number' => $registrationNumber,
            // Commit/create creates accounts without a usable password; credentials are issued separately.
            'password' => Hash::make(Str::random(64)),
            'must_change_password' => true,
            'temporary_password_expires_at' => null,
            'status' => $status,
            'status_reason' => $statusReason,
        ]);

        $this->syncIdentifiers(
            userId: $user->id,
            email: $email,
            admissionNumber: $admissionNumber,
            registrationNumber: $registrationNumber,
            sbteNumber: $sbteNumber,
        );

        return $user;
    }

    public function syncIdentifiers(
        string $userId,
        ?string $email,
        string $admissionNumber,
        string $registrationNumber,
        ?string $sbteNumber = null,
    ): void {
        /** @var User $user */
        $user = User::query()->findOrFail($userId);
        $user->forceFill([
            'email' => $email,
            'registration_number' => $registrationNumber,
        ])->save();

        $desired = [
            'admission_number' => $admissionNumber,
            'registration_number' => $registrationNumber,
        ];

        if ($email !== null && trim($email) !== '') {
            $desired['email'] = $email;
        }
        if ($sbteNumber !== null && trim($sbteNumber) !== '') {
            $desired['sbte_number'] = $sbteNumber;
        }

        // Remove stale student identifier kinds that were cleared or changed
        UserIdentifier::query()
            ->where('user_id', $userId)
            ->whereIn('kind', ['email', 'admission_number', 'registration_number', 'sbte_number'])
            ->whereNotIn('kind', array_keys($desired))
            ->delete();

        foreach ($desired as $kind => $raw) {
            $trimmed = trim($raw);
            $normalised = UserIdentifier::normalise($trimmed, $kind);

            UserIdentifier::query()->updateOrCreate(
                ['user_id' => $userId, 'kind' => $kind],
                ['value' => $trimmed, 'value_normalised' => $normalised]
            );
        }
    }

    public function findExistingIdentifierValues(array $normalisedValues): array
    {
        if ($normalisedValues === []) {
            return [];
        }

        /** @var list<string> $existing */
        $existing = UserIdentifier::query()
            ->whereIn('value_normalised', $normalisedValues)
            ->pluck('value_normalised')
            ->all();

        return $existing;
    }

    public function isEligibleForCredentialIssue(string $userId): bool
    {
        /** @var User|null $user */
        $user = User::query()->find($userId);

        return $user !== null
            && $user->type === 'student'
            && $user->status === 'active'
            && $user->last_login_at === null;
    }

    public function issueTemporaryPassword(string $userId, ?int $ttlHours = null): array
    {
        /** @var User $user */
        $user = User::query()->findOrFail($userId);
        $issued = $this->temporaryPasswordIssuer->issue($user, null, $ttlHours);

        return [
            'temporary_password' => $issued->temporaryPassword,
            'expires_at' => $issued->expiresAt->toIso8601String(),
        ];
    }

    public function deleteUnactivatedStudentUser(string $userId): void
    {
        /** @var User|null $user */
        $user = User::query()->lockForUpdate()->find($userId);
        if ($user === null) {
            return;
        }

        if ($user->type !== 'student') {
            throw new \DomainException("Refusing to delete non-student user [{$userId}].");
        }
        if ($user->last_login_at !== null) {
            throw new \DomainException("Refusing to delete student user [{$userId}]: user has already logged in.");
        }
        if ($user->temporary_password_expires_at !== null) {
            throw new \DomainException("Refusing to delete student user [{$userId}]: temporary credentials have already been issued.");
        }
        if (! $user->must_change_password) {
            throw new \DomainException("Refusing to delete student user [{$userId}]: password has already been changed.");
        }
        if ($user->tokens()->exists()) {
            throw new \DomainException("Refusing to delete student user [{$userId}]: active access tokens exist.");
        }

        UserIdentifier::query()->where('user_id', $userId)->delete();
        $user->delete();
    }
}
