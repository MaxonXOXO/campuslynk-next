<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Core\Audit\ScopedActivity;
use App\Modules\Identity\Models\ImpersonationSession;
use App\Modules\Identity\Models\PersonalAccessToken;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class ImpersonateUserAction
{
    /** @var list<int> */
    public const array ALLOWED_DURATIONS = [15, 30, 60];

    /**
     * @return array{
     *     token: string,
     *     user: User,
     *     session_id: string,
     *     read_only: bool,
     *     expires_at: Carbon,
     *     ticket: string
     * }
     */
    public function execute(
        User $admin,
        string $targetUserId,
        string $ticket,
        string $reason,
        int $durationMinutes = 30
    ): array {
        // 1. Prohibit nested impersonation (cannot impersonate while already in an impersonation session)
        $adminToken = $admin->currentAccessToken();
        if (PersonalAccessToken::resolveImpersonation($adminToken)['is_impersonation']) {
            throw new InvalidArgumentException('Nested impersonation is prohibited.');
        }

        if (! in_array($durationMinutes, self::ALLOWED_DURATIONS, true)) {
            throw new InvalidArgumentException('Duration must be one of 15, 30, or 60 minutes.');
        }

        $trimmedReason = trim($reason);
        if (mb_strlen($trimmedReason) < 10) {
            throw new InvalidArgumentException('Impersonation reason must be at least 10 characters.');
        }

        /** @var User $targetUser */
        $targetUser = User::findOrFail($targetUserId);

        if ($targetUser->id === $admin->id) {
            throw new InvalidArgumentException('Cannot impersonate self.');
        }

        // Fetch active role keys of the target user
        /** @var list<string> $targetRoleKeys */
        $targetRoleKeys = Role::whereIn(
            'id',
            RoleAssignment::where('user_id', $targetUser->id)->active()->pluck('role_id')
        )->pluck('key')->all();

        if (in_array('super_admin', $targetRoleKeys, true)) {
            throw new InvalidArgumentException('Impersonation of another Super Admin is prohibited.');
        }

        // ADR-0004: All impersonation sessions are strictly read-only for EVERY target user.
        // Use DB now() as the single time source for both session and token expires_at.
        $abilities = ['impersonation:read_only'];

        /** @var object{started_at: string, expires_at: string} $dbTimes */
        $dbTimes = DB::connection('tenant')->selectOne(
            "SELECT now() AS started_at, (now() + (? || ' minutes')::interval) AS expires_at",
            [$durationMinutes]
        );
        $startedAt = Carbon::parse($dbTimes->started_at);
        $expiresAt = Carbon::parse($dbTimes->expires_at);

        /** @var ImpersonationSession $session */
        $session = ImpersonationSession::create([
            'admin_user_id' => $admin->id,
            'target_user_id' => $targetUser->id,
            'ticket' => $ticket,
            'reason' => $trimmedReason,
            'started_at' => $startedAt,
            'expires_at' => $expiresAt,
        ]);

        // Issue time-limited Sanctum token with explicit impersonator/session metadata columns
        $token = $targetUser->createToken(
            name: "support-session:{$ticket}",
            abilities: $abilities,
            expiresAt: $expiresAt
        );
        $token->accessToken->forceFill([
            'impersonator_user_id' => $admin->id,
            'impersonation_session_id' => $session->id,
        ])->save();

        // Security audit trail (visible in target user's security log and tenant audit log)
        ScopedActivity::log('security', subjectUserId: $targetUser->id)
            ->event('impersonation.started')
            ->performedOn($targetUser)
            ->causedBy($admin)
            ->withProperties([
                'admin_id' => $admin->id,
                'target_user_id' => $targetUser->id,
                'session_id' => $session->id,
                'ticket' => $ticket,
                'reason' => $trimmedReason,
                'duration_minutes' => $durationMinutes,
                'read_only' => true,
                'roles' => $targetRoleKeys,
                'expires_at' => $expiresAt->toIso8601String(),
            ])
            ->log("Started impersonation session for [{$targetUser->name}] ({$ticket}) - read_only: true");

        return [
            'token' => $token->plainTextToken,
            'user' => $targetUser,
            'session_id' => $session->id,
            'read_only' => true,
            'expires_at' => $expiresAt,
            'ticket' => $ticket,
        ];
    }
}
