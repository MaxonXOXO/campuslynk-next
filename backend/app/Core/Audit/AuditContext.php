<?php

declare(strict_types=1);

namespace App\Core\Audit;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

final class AuditContext
{
    private ?string $actorUserId = null;

    private ?string $impersonatorUserId = null;

    private ?string $requestId = null;

    private ?string $source = null;

    private bool $populated = false;

    public function populate(
        ?string $actorUserId,
        ?string $impersonatorUserId,
        string $requestId,
        string $source,
    ): void {
        $this->actorUserId = $actorUserId !== null && $actorUserId !== '' ? $actorUserId : null;
        $this->impersonatorUserId = $impersonatorUserId !== null && $impersonatorUserId !== '' ? $impersonatorUserId : null;
        $this->requestId = $requestId !== '' ? $requestId : null;
        $this->source = $source !== '' ? $source : 'unattributed';
        $this->populated = true;
    }

    public function setActor(?string $actorUserId, ?string $impersonatorUserId = null): void
    {
        $this->actorUserId = $actorUserId !== null && $actorUserId !== '' ? $actorUserId : null;
        $this->impersonatorUserId = $impersonatorUserId !== null && $impersonatorUserId !== '' ? $impersonatorUserId : null;

        if ($this->populated && DB::connection('tenant')->transactionLevel() > 0) {
            DB::connection('tenant')->selectOne(
                "SELECT set_config('app.actor_user_id', ?, true), set_config('app.impersonator_user_id', ?, true)",
                [
                    $this->actorUserId ?? '',
                    $this->impersonatorUserId ?? '',
                ]
            );
        }
    }

    public function isPopulated(): bool
    {
        return $this->populated;
    }

    public function actorUserId(): ?string
    {
        return $this->actorUserId;
    }

    public function impersonatorUserId(): ?string
    {
        return $this->impersonatorUserId;
    }

    public function requestId(): ?string
    {
        return $this->requestId;
    }

    public function source(): ?string
    {
        return $this->source;
    }

    /**
     * @return array{
     *     actor_user_id: string|null,
     *     impersonator_user_id: string|null,
     *     request_id: string|null,
     *     source: string|null
     * }
     */
    public function toPayload(): array
    {
        return [
            'actor_user_id' => $this->actorUserId,
            'impersonator_user_id' => $this->impersonatorUserId,
            'request_id' => $this->requestId,
            'source' => $this->source,
        ];
    }

    public function applyToConnection(Connection $connection): void
    {
        if (! $this->populated) {
            return;
        }

        $connection->selectOne(
            "SELECT set_config('app.actor_user_id', ?, true), set_config('app.impersonator_user_id', ?, true), set_config('app.request_id', ?, true), set_config('app.source', ?, true)",
            [
                $this->actorUserId ?? '',
                $this->impersonatorUserId ?? '',
                $this->requestId ?? '',
                $this->source ?? 'unattributed',
            ]
        );
    }

    public function forget(): void
    {
        $this->actorUserId = null;
        $this->impersonatorUserId = null;
        $this->requestId = null;
        $this->source = null;
        $this->populated = false;
    }
}
