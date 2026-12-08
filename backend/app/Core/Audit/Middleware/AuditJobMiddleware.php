<?php

declare(strict_types=1);

namespace App\Core\Audit\Middleware;

use App\Core\Audit\AuditContext;
use App\Core\Audit\Contracts\WrapsInAuditTransaction;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AuditJobMiddleware
{
    /**
     * Hydrate transaction-local AuditContext from the queued job payload
     * and clear it in finally.
     *
     * @param  Closure(object): void  $next
     */
    public function handle(object $job, Closure $next): void
    {
        /** @var AuditContext $auditContext */
        $auditContext = app(AuditContext::class);

        $payload = [];
        if (property_exists($job, 'job') && is_object($job->job) && method_exists($job->job, 'payload')) {
            /** @var array<string, mixed> $rawPayload */
            $rawPayload = $job->job->payload();
            $payload = $rawPayload;
        }

        $ctx = is_array($payload['audit_context'] ?? null) ? $payload['audit_context'] : null;
        $source = 'job:'.class_basename($job);

        if ($ctx !== null) {
            $auditContext->populate(
                actorUserId: is_string($ctx['actor_user_id'] ?? null) ? $ctx['actor_user_id'] : null,
                impersonatorUserId: is_string($ctx['impersonator_user_id'] ?? null) ? $ctx['impersonator_user_id'] : null,
                requestId: is_string($ctx['request_id'] ?? null) && $ctx['request_id'] !== ''
                    ? $ctx['request_id']
                    : (string) Str::ulid(),
                source: $source,
            );
        } elseif ($auditContext->isPopulated()) {
            $auditContext->populate(
                actorUserId: $auditContext->actorUserId(),
                impersonatorUserId: $auditContext->impersonatorUserId(),
                requestId: $auditContext->requestId() ?? (string) Str::ulid(),
                source: $source,
            );
        } else {
            $auditContext->populate(
                actorUserId: null,
                impersonatorUserId: null,
                requestId: (string) Str::ulid(),
                source: $source,
            );
        }

        try {
            if ($job instanceof WrapsInAuditTransaction) {
                DB::connection('tenant')->transaction(static function () use ($next, $job): void {
                    $next($job);
                });

                return;
            }

            $next($job);
        } finally {
            $auditContext->forget();
        }
    }
}
