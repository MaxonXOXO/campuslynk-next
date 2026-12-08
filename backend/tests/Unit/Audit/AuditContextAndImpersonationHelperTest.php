<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Core\Audit\Middleware\AssignAuditRequestContext;
use App\Modules\Identity\Models\PersonalAccessToken;
use App\Modules\Identity\Services\DeviceLabelResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Laravel\Sanctum\TransientToken;

test('AuditContext populates, converts to payload, and forgets cleanly', function (): void {
    $ctx = new AuditContext;
    expect($ctx->isPopulated())->toBeFalse();

    $actorId = (string) Str::ulid();
    $impersonatorId = (string) Str::ulid();
    $requestId = (string) Str::ulid();

    $ctx->populate($actorId, $impersonatorId, $requestId, 'http');

    expect($ctx->isPopulated())->toBeTrue()
        ->and($ctx->actorUserId())->toBe($actorId)
        ->and($ctx->impersonatorUserId())->toBe($impersonatorId)
        ->and($ctx->requestId())->toBe($requestId)
        ->and($ctx->source())->toBe('http')
        ->and($ctx->toPayload())->toBe([
            'actor_user_id' => $actorId,
            'impersonator_user_id' => $impersonatorId,
            'request_id' => $requestId,
            'source' => 'http',
        ]);

    $ctx->forget();

    expect($ctx->isPopulated())->toBeFalse()
        ->and($ctx->actorUserId())->toBeNull()
        ->and($ctx->impersonatorUserId())->toBeNull()
        ->and($ctx->requestId())->toBeNull()
        ->and($ctx->source())->toBeNull();
});

test('PersonalAccessToken impersonation helper handles null, TransientToken, normal token, and impersonation token', function (): void {
    expect(PersonalAccessToken::resolveImpersonation(null))->toBe([
        'is_impersonation' => false,
        'impersonator_user_id' => null,
        'impersonation_session_id' => null,
    ]);

    $transient = new TransientToken;
    expect(PersonalAccessToken::resolveImpersonation($transient))->toBe([
        'is_impersonation' => false,
        'impersonator_user_id' => null,
        'impersonation_session_id' => null,
    ]);
    expect(DeviceLabelResolver::isSupportSession($transient))->toBeFalse();

    $normalToken = new PersonalAccessToken;
    $normalToken->name = 'web-session';
    $normalToken->abilities = ['*'];
    expect($normalToken->isImpersonation())->toBeFalse()
        ->and($normalToken->impersonatorUserId())->toBeNull()
        ->and($normalToken->impersonationSessionId())->toBeNull()
        ->and(DeviceLabelResolver::isSupportSession($normalToken))->toBeFalse();

    $adminId = (string) Str::ulid();
    $sessionId = (string) Str::ulid();
    $impToken = new PersonalAccessToken;
    $impToken->name = 'support-session:TICKET-1';
    $impToken->abilities = ['impersonation:read_only'];
    $impToken->impersonator_user_id = $adminId;
    $impToken->impersonation_session_id = $sessionId;

    expect(PersonalAccessToken::resolveImpersonation($impToken))->toBe([
        'is_impersonation' => true,
        'impersonator_user_id' => $adminId,
        'impersonation_session_id' => $sessionId,
    ]);
    expect(DeviceLabelResolver::isSupportSession($impToken))->toBeTrue();
});

test('AssignAuditRequestContext accepts valid X-Request-Id and discards invalid values', function (): void {
    $ctx = new AuditContext;
    $middleware = new AssignAuditRequestContext($ctx);

    // Valid client X-Request-Id
    $validRequest = Request::create('/api/v1/batches', 'POST', [], [], [], [
        'HTTP_X_REQUEST_ID' => 'req_abc-123.XYZ',
    ]);
    $validResponse = $middleware->handle($validRequest, static fn () => new Response('ok'));
    expect($validResponse->headers->get('X-Request-Id'))->toBe('req_abc-123.XYZ')
        ->and($ctx->requestId())->toBe('req_abc-123.XYZ')
        ->and($ctx->source())->toBe('http');

    $ctx->forget();

    // Invalid client X-Request-Id (too short / bad chars) -> replaced with ULID
    $invalidRequest = Request::create('/api/v1/batches', 'POST', [], [], [], [
        'HTTP_X_REQUEST_ID' => '../bad;drop',
    ]);
    $invalidResponse = $middleware->handle($invalidRequest, static fn () => new Response('ok'));
    $generated = $invalidResponse->headers->get('X-Request-Id');
    expect($generated)->not->toBe('../bad;drop')
        ->and(Str::isUlid((string) $generated))->toBeTrue()
        ->and($ctx->requestId())->toBe($generated);
});
