<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Core\Audit\ScopedActivity;
use App\Core\Http\ProblemDetails;
use App\Modules\Identity\Actions\ImpersonateUserAction;
use App\Modules\Identity\Http\Requests\ImpersonateRequest;
use App\Modules\Identity\Models\ImpersonationSession;
use App\Modules\Identity\Models\PersonalAccessToken;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

class ImpersonationController
{
    public function start(ImpersonateRequest $request, ImpersonateUserAction $action): JsonResponse
    {
        /** @var User $admin */
        $admin = $request->user();

        try {
            $duration = $request->validated('duration_minutes');
            $data = $action->execute(
                admin: $admin,
                targetUserId: (string) $request->validated('user_id'),
                ticket: (string) $request->validated('ticket'),
                reason: (string) $request->validated('reason'),
                durationMinutes: is_numeric($duration) ? (int) $duration : 30,
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'type' => ProblemDetails::type('forbidden'),
                'title' => 'Forbidden',
                'status' => 403,
                'detail' => $e->getMessage(),
            ], 403, ['Content-Type' => 'application/problem+json']);
        }

        return response()->json([
            'data' => [
                'token' => $data['token'],
                'user' => [
                    'id' => $data['user']->id,
                    'name' => $data['user']->name,
                    'email' => $data['user']->email,
                    'type' => $data['user']->type,
                ],
                'session_id' => $data['session_id'],
                'read_only' => $data['read_only'],
                'expires_at' => $data['expires_at']->toIso8601String(),
                'ticket' => $data['ticket'],
            ],
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
            'links' => [
                'self' => url('/api/v1/impersonation'),
                'stop' => url('/api/v1/impersonation/stop'),
            ],
        ], Response::HTTP_CREATED);
    }

    public function stop(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user->currentAccessToken();

        $sessionId = $request->input('session_id');
        if (is_string($sessionId) && $sessionId !== '') {
            /** @var ImpersonationSession|null $session */
            $session = ImpersonationSession::find($sessionId);
            if ($session === null) {
                return response()->json([
                    'type' => ProblemDetails::type('not-found'),
                    'title' => 'Impersonation Session Not Found',
                    'status' => 404,
                    'detail' => 'Impersonation session was not found.',
                ], 404, ['Content-Type' => 'application/problem+json']);
            }

            $isOwnerOrAdmin = $session->admin_user_id === $user->id
                || RoleAssignment::where('user_id', $user->id)
                    ->active()
                    ->whereIn('role_id', Role::whereIn('key', ['super_admin', 'principal'])->pluck('id'))
                    ->exists();

            if (! $isOwnerOrAdmin) {
                return response()->json([
                    'type' => ProblemDetails::type('forbidden'),
                    'title' => 'Forbidden',
                    'status' => 403,
                    'detail' => 'You are not authorized to terminate this impersonation session.',
                ], 403, ['Content-Type' => 'application/problem+json']);
            }

            if ($session->ended_at === null) {
                $session->ended_at = Carbon::now();
                $session->ended_by = $session->admin_user_id === $user->id ? 'manual' : 'revoked';
                $session->save();
            }

            PersonalAccessToken::where('impersonation_session_id', $session->id)->delete();

            ScopedActivity::log('security', subjectUserId: $session->target_user_id)
                ->event('impersonation.stopped')
                ->performedOn($session)
                ->causedBy($user)
                ->log("Terminated impersonation session [{$session->id}] ({$session->ended_by}).");

            return response()->json([
                'data' => [
                    'message' => 'Impersonation session concluded.',
                ],
                'meta' => [
                    'timestamp' => now()->toIso8601String(),
                ],
            ], Response::HTTP_OK);
        }

        if ($token instanceof PersonalAccessToken) {
            $tokenSessionId = $token->impersonationSessionId();
            if ($tokenSessionId !== null) {
                ImpersonationSession::whereKey($tokenSessionId)
                    ->whereNull('ended_at')
                    ->update([
                        'ended_at' => Carbon::now(),
                        'ended_by' => 'manual',
                    ]);

                PersonalAccessToken::where('impersonation_session_id', $tokenSessionId)->delete();
            }

            ScopedActivity::log('security', subjectUserId: $user->id)
                ->event('impersonation.stopped')
                ->performedOn($user)
                ->log("Concluded impersonation token [{$token->id}] for user [{$user->name}].");

            if ($token->exists) {
                $token->delete();
            }
        }

        return response()->json([
            'data' => [
                'message' => 'Impersonation session concluded.',
            ],
            'meta' => [
                'timestamp' => now()->toIso8601String(),
            ],
        ], Response::HTTP_OK);
    }
}
