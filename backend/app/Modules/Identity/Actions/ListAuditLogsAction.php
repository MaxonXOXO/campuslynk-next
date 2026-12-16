<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Core\Authorization\ScopeLabelValidator;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AuditPropertyRedactor;
use App\Modules\Organisation\Contracts\ScopeDirectoryContract;
use Illuminate\Support\Facades\DB;

final class ListAuditLogsAction
{
    public const DEFAULT_PER_PAGE = 25;

    public const MAX_PER_PAGE = 100;

    /** @var list<string> */
    private const ACADEMIC_ALLOWED_LOGS = ['identity', 'organisation', 'rbac', 'students'];

    /**
     * Default-deny allowlist for Super Admin, keyed by (log_name => list<event>).
     * Academic operational and student-profile events are excluded by default.
     *
     * @var array<string, list<string>>
     */
    private const SUPER_ADMIN_ALLOWLIST = [
        'identity' => [
            'user.created',
            'user.updated',
            'user.approved',
            'user.rejected',
            'user.profile_updated',
            'user.avatar_updated',
            'user.avatar_removed',
            'staff.self_registered',
            'staff.resubmitted',
            'staff_import.previewed',
            'staff_import.committed',
            'setting.updated',
        ],
        'rbac' => [
            'role_assignment.created',
            'role_assignment.revoked',
            'role_assignment.replaced',
            'role_assignment.auto_archived',
            'principal.appointed',
            'principal.replaced',
        ],
        'students' => [
            'student_credentials.reset',
            'student_credentials.batch_issued',
            'student_credentials.batch_reissued',
        ],
        'security' => [
            'user.suspended',
            'user.reactivated',
            'user.deactivated',
            'user.unlocked',
            'temp_password.reset',
            'user.first_login_activated',
            'user.password_changed',
            'session.revoked',
            'session.revoked_others',
            'impersonation.started',
            'impersonation.stopped',
        ],
        'organisation' => [
            'setup.step_updated',
            'setup.locked',
            'setup.unlocked',
            'signup_policy.defaults_initialized',
        ],
    ];

    public function __construct(
        private readonly ScopeDirectoryContract $scopeDirectory,
    ) {}

    /**
     * @param array{
     *     log_name?: string|null,
     *     event?: string|null,
     *     causer_id?: string|null,
     *     from?: string|null,
     *     to?: string|null,
     *     search?: string|null,
     *     page?: int,
     *     per_page?: int
     * } $filters
     * @return array{
     *     data: list<array<string, mixed>>,
     *     meta: array{current_page: int, last_page: int, per_page: int, total: int}
     * }
     */
    public function execute(User $actor, array $filters): array
    {
        $assignments = RoleAssignment::query()
            ->active()
            ->where('user_id', $actor->id)
            ->whereHas('role', static fn ($q) => $q->whereRaw('is_active IS TRUE'))
            ->with('role')
            ->get();

        $isPrincipal = $assignments->contains(
            static fn (RoleAssignment $a): bool => $a->role->key === 'principal' && $a->scope_type === 'institution'
        );
        $isSuperAdmin = $assignments->contains(
            static fn (RoleAssignment $a): bool => $a->role->key === 'super_admin' && $a->scope_type === 'institution'
        );

        /** @var list<string> $deptLabels */
        $deptLabels = $assignments
            ->filter(static fn (RoleAssignment $a): bool => in_array($a->role->key, ['hod', 'gen_dept_coordinator'], true)
                && $a->scope_type === 'department')
            ->pluck('scope_label')
            ->unique()
            ->values()
            ->all();

        /** @var list<string> $tutorBatchLabels */
        $tutorBatchLabels = $assignments
            ->filter(static fn (RoleAssignment $a): bool => $a->role->key === 'tutor' && $a->scope_type === 'batch')
            ->pluck('scope_label')
            ->unique()
            ->values()
            ->all();

        $perPage = min(
            max((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE), 1),
            self::MAX_PER_PAGE
        );
        $page = max((int) ($filters['page'] ?? 1), 1);

        $query = DB::connection('tenant')
            ->table('activity_log')
            ->leftJoin('users', 'users.id', '=', 'activity_log.causer_id')
            ->select([
                'activity_log.id',
                'activity_log.log_name',
                'activity_log.event',
                'activity_log.description',
                'activity_log.subject_type',
                'activity_log.subject_id',
                'activity_log.causer_id',
                'users.name as causer_name',
                'users.email as causer_email',
                'activity_log.department_scope_label',
                'activity_log.batch_scope_label',
                'activity_log.subject_user_id',
                'activity_log.properties',
                'activity_log.created_at',
            ]);

        $maskSensitivePii = false;

        if ($isPrincipal) {
            $query->whereIn('activity_log.log_name', self::ACADEMIC_ALLOWED_LOGS);
        } elseif ($isSuperAdmin) {
            $query->where(static function ($allow): void {
                foreach (self::SUPER_ADMIN_ALLOWLIST as $logName => $events) {
                    $allow->orWhere(static function ($pair) use ($logName, $events): void {
                        $pair->where('activity_log.log_name', $logName)
                            ->whereIn('activity_log.event', $events);
                    });
                }
            });
        } elseif ($deptLabels !== [] || $tutorBatchLabels !== []) {
            $maskSensitivePii = true;
            $query->whereIn('activity_log.log_name', self::ACADEMIC_ALLOWED_LOGS);

            /** @var list<string> $visibleBatchLabels */
            $visibleBatchLabels = $tutorBatchLabels;

            if ($deptLabels !== []) {
                foreach ($deptLabels as $label) {
                    ScopeLabelValidator::validate($label);
                }
                $pattern = '*.'.implode('|', $deptLabels).'.*';
                $deptBatchLabels = $this->scopeDirectory->query()
                    ->where('scope_type', 'batch')
                    ->where(static function ($q) use ($pattern): void {
                        $q->whereRaw('managing_path ~ ?::lquery', [$pattern])
                            ->orWhereRaw('home_path ~ ?::lquery', [$pattern]);
                    })
                    ->pluck('scope_label')
                    ->all();

                $visibleBatchLabels = array_values(array_unique(array_merge($visibleBatchLabels, $deptBatchLabels)));
            }

            // Pre-existing untagged rows (all scope columns NULL) are excluded for HOD/GenCoord/Tutor.
            $query->where(static function ($scoped) use ($deptLabels, $visibleBatchLabels): void {
                $applied = false;
                if ($deptLabels !== []) {
                    $scoped->whereIn('activity_log.department_scope_label', $deptLabels);
                    $applied = true;
                }
                if ($visibleBatchLabels !== []) {
                    if ($applied) {
                        $scoped->orWhereIn('activity_log.batch_scope_label', $visibleBatchLabels);
                    } else {
                        $scoped->whereIn('activity_log.batch_scope_label', $visibleBatchLabels);
                    }
                }
            });
        } else {
            // Fail closed if actor lacks any audit-eligible assignment.
            $query->whereRaw('1 = 0');
        }

        if (isset($filters['log_name']) && trim($filters['log_name']) !== '') {
            $query->where('activity_log.log_name', trim($filters['log_name']));
        }

        if (isset($filters['event']) && trim($filters['event']) !== '') {
            $query->where('activity_log.event', trim($filters['event']));
        }

        if (isset($filters['causer_id']) && trim($filters['causer_id']) !== '') {
            $query->where('activity_log.causer_id', trim($filters['causer_id']));
        }

        if (isset($filters['from']) && trim($filters['from']) !== '') {
            $query->where('activity_log.created_at', '>=', trim($filters['from']));
        }

        if (isset($filters['to']) && trim($filters['to']) !== '') {
            $query->where('activity_log.created_at', '<=', trim($filters['to']));
        }

        // Search matches ONLY event, log_name, and causer's name — never LIKE over JSON properties.
        if (isset($filters['search']) && trim($filters['search']) !== '') {
            $needle = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($filters['search'])).'%';
            $query->where(function ($q) use ($needle): void {
                $q->where('activity_log.event', 'ILIKE', $needle)
                    ->orWhere('activity_log.log_name', 'ILIKE', $needle)
                    ->orWhere('users.name', 'ILIKE', $needle);
            });
        }

        $total = (int) (clone $query)->count();
        $lastPage = max((int) ceil($total / $perPage), 1);

        $rows = $query
            ->orderByDesc('activity_log.created_at')
            ->orderByDesc('activity_log.id')
            ->forPage($page, $perPage)
            ->get();

        $items = [];
        foreach ($rows as $row) {
            $decoded = is_string($row->properties) ? json_decode($row->properties, true) : $row->properties;
            /** @var array<string, mixed> $props */
            $props = is_array($decoded) ? $decoded : [];

            $items[] = [
                'id' => (string) $row->id,
                'log_name' => $row->log_name !== null ? (string) $row->log_name : null,
                'event' => $row->event !== null ? (string) $row->event : null,
                'description' => (string) $row->description,
                'subject_type' => $row->subject_type !== null ? (string) $row->subject_type : null,
                'subject_id' => $row->subject_id !== null ? (string) $row->subject_id : null,
                'causer_id' => $row->causer_id !== null ? (string) $row->causer_id : null,
                'causer_name' => $row->causer_name !== null ? (string) $row->causer_name : null,
                'causer_email' => $row->causer_email !== null ? (string) $row->causer_email : null,
                'department_scope_label' => $row->department_scope_label !== null ? (string) $row->department_scope_label : null,
                'batch_scope_label' => $row->batch_scope_label !== null ? (string) $row->batch_scope_label : null,
                'subject_user_id' => $row->subject_user_id !== null ? (string) $row->subject_user_id : null,
                'properties' => AuditPropertyRedactor::redact($props, $maskSensitivePii),
                'created_at' => $row->created_at !== null ? (string) $row->created_at : null,
            ];
        }

        return [
            'data' => $items,
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
            ],
        ];
    }
}
