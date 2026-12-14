<?php

declare(strict_types=1);

namespace App\Modules\Identity\Contracts;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\TemporaryPasswordResult;
use Illuminate\Support\Carbon;

interface IssuesTemporaryPasswordContract
{
    /**
     * Generate a cryptographically random temporary password formatted for display.
     */
    public function generatePassword(): string;

    /**
     * Normalise a submitted temporary password (strip spaces and hyphens, uppercase).
     */
    public function normalise(string $password): string;

    /**
     * Compute the expiry timestamp for a newly issued temporary password.
     */
    public function resolveExpiresAt(?int $ttlHours = null): Carbon;

    /**
     * Issue and persist a temporary password on an existing user account.
     */
    public function issue(User $user, ?string $explicitPassword = null, ?int $ttlHours = null): TemporaryPasswordResult;
}
