<?php

declare(strict_types=1);

namespace App\Modules\Identity\Middleware;

use App\Core\Http\ProblemDetails;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\ScopeAuthorizer;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePermission
{
    public function __construct(
        protected ScopeAuthorizer $authorizer
    ) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json([
                'type' => ProblemDetails::type('unauthorized'),
                'title' => 'Unauthorized',
                'status' => 401,
                'detail' => 'Authentication required.',
            ], 401, ['Content-Type' => 'application/problem+json']);
        }

        $candidates = array_values(array_filter(array_map('trim', explode('|', $permission))));
        $allowed = false;
        foreach ($candidates as $candidate) {
            if ($this->authorizer->can($user, $candidate)) {
                $allowed = true;
                break;
            }
        }

        if (! $allowed) {
            return response()->json([
                'type' => ProblemDetails::type('forbidden'),
                'title' => 'Forbidden',
                'status' => 403,
                'detail' => "User does not possess the required permission [{$permission}].",
            ], 403, ['Content-Type' => 'application/problem+json']);
        }

        return $next($request);
    }
}
