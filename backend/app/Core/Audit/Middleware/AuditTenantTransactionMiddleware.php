<?php

declare(strict_types=1);

namespace App\Core\Audit\Middleware;

use App\Core\Audit\AuditContext;
use App\Core\Audit\Contracts\ImpersonationTokenContract;
use App\Core\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class AuditTenantTransactionMiddleware
{
    public function __construct(
        private readonly AuditContext $auditContext,
        private readonly TenantContext $tenantContext,
    ) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() || ! $this->tenantContext->hasTenant()) {
            return $next($request);
        }

        $user = $request->user();
        $actorId = $user !== null ? (string) $user->getAuthIdentifier() : null;
        $impersonatorId = null;

        if ($user !== null) {
            $token = $user->currentAccessToken();
            if ($token instanceof ImpersonationTokenContract) {
                $impersonatorId = $token->impersonatorUserId();
            }
        }

        $this->auditContext->setActor($actorId, $impersonatorId);

        if (! (bool) config('audit.http_transaction_wrapper_enabled', true)) {
            return $next($request);
        }

        $route = $request->route();
        $routeName = $route?->getName();

        /** @var list<string> $bypassRoutes */
        $bypassRoutes = config('audit.bypass_routes', []);
        if ($routeName !== null && in_array($routeName, $bypassRoutes, true)) {
            return $next($request);
        }

        /** @var list<string> $wrappedRoutes */
        $wrappedRoutes = config('audit.wrapped_routes', []);
        if ($routeName === null || ! in_array($routeName, $wrappedRoutes, true)) {
            return $next($request);
        }

        /** @var Response $response */
        $response = DB::connection('tenant')->transaction(static fn (): Response => $next($request));

        return $response;
    }
}
