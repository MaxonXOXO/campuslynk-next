<?php

declare(strict_types=1);

namespace App\Modules\Students\Services;

use App\Core\Contracts\ScopedResource;

final readonly class BatchScopedResource implements ScopedResource
{
    public function __construct(
        private string $homePath,
        private string $managingPath,
    ) {}

    public function getManagingScopePath(): string
    {
        return $this->managingPath;
    }

    public function getHomeScopePath(): string
    {
        return $this->homePath;
    }
}
