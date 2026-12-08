<?php

declare(strict_types=1);

namespace App\Core\Audit\Contracts;

interface ImpersonationTokenContract
{
    public function isImpersonation(): bool;

    public function impersonatorUserId(): ?string;

    public function impersonationSessionId(): ?string;
}
