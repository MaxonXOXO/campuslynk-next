<?php

declare(strict_types=1);

namespace App\Core\Audit\Middleware;

use App\Core\Audit\AuditContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class AssignAuditRequestContext
{
    private const string REQUEST_ID_PATTERN = '/^[A-Za-z0-9._-]{8,64}$/';

    public function __construct(
        private readonly AuditContext $auditContext,
    ) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $clientRequestId = $request->header('X-Request-Id');
        $requestId = is_string($clientRequestId) && preg_match(self::REQUEST_ID_PATTERN, $clientRequestId) === 1
            ? $clientRequestId
            : (string) Str::ulid();

        $this->auditContext->populate(
            actorUserId: null,
            impersonatorUserId: null,
            requestId: $requestId,
            source: 'http',
        );

        $response = $next($request);
        $response->headers->set('X-Request-Id', $requestId);

        return $response;
    }
}
