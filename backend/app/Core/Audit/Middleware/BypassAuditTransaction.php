<?php

declare(strict_types=1);

namespace App\Core\Audit\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marker middleware for bulk/long or external-IO routes that bypass the
 * request-wide tenant transaction wrapper and manage chunk transactions directly.
 */
final class BypassAuditTransaction
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }
}
