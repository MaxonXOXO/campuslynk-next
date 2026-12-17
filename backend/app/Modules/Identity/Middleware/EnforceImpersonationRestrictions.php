<?php

declare(strict_types=1);

namespace App\Modules\Identity\Middleware;

use App\Core\Http\ProblemDetails;
use App\Modules\Identity\Models\ImpersonationSession;
use App\Modules\Identity\Models\PersonalAccessToken;
use App\Modules\Identity\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnforceImpersonationRestrictions
{
    /**
     * Enforce ADR-0004 read-only restrictions for impersonation sessions.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User) {
            $token = $user->currentAccessToken();
            $impersonation = PersonalAccessToken::resolveImpersonation($token);

            if ($impersonation['is_impersonation']) {
                $method = strtoupper($request->method());
                $isStopEndpoint = $request->is('api/v1/impersonation/stop') && $method === 'POST';

                // Allow impersonation termination idempotently even if the session has expired or been revoked
                if ($isStopEndpoint) {
                    return $next($request);
                }

                $sessionId = $impersonation['impersonation_session_id'];
                if ($sessionId !== null) {
                    $isActive = ImpersonationSession::query()
                        ->whereKey($sessionId)
                        ->whereNull('ended_at')
                        ->where('expires_at', '>', DB::connection('tenant')->raw('now()'))
                        ->exists();

                    if (! $isActive) {
                        return response()->json([
                            'type' => ProblemDetails::type('impersonation_expired'),
                            'title' => 'Impersonation Session Expired',
                            'status' => 401,
                            'detail' => 'This impersonation session has expired or been terminated.',
                        ], 401, ['Content-Type' => 'application/problem+json']);
                    }
                }

                // 1. Prohibit endpoints explicitly flagged with side effects or without_impersonation
                $route = $request->route();
                if ($route !== null) {
                    $middleware = $route->gatherMiddleware();
                    $hasSideEffects = in_array('without_impersonation', $middleware, true)
                        || in_array(WithoutImpersonation::class, $middleware, true)
                        || in_array('side_effects', $middleware, true)
                        || ($route->getAction('without_impersonation') === true);

                    if ($hasSideEffects) {
                        return response()->json([
                            'type' => ProblemDetails::type('forbidden'),
                            'title' => 'Impersonation Prohibited',
                            'status' => 403,
                            'detail' => 'Endpoints with side effects cannot be executed during an impersonation session.',
                        ], 403, ['Content-Type' => 'application/problem+json']);
                    }
                }

                // 2. Allow only safe read-only methods (stop endpoint already handled above)
                $isSafeMethod = in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);

                if (! $isSafeMethod) {
                    return response()->json([
                        'type' => ProblemDetails::type('forbidden'),
                        'title' => 'Read-Only Impersonation Session',
                        'status' => 403,
                        'detail' => 'State-mutating operations are strictly prohibited during a read-only impersonation session.',
                    ], 403, ['Content-Type' => 'application/problem+json']);
                }
            }
        }

        return $next($request);
    }
}
