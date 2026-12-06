<?php

declare(strict_types=1);

use App\Core\Audit\AuditTrigger;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Tables to backfill with explicit per-table secret and PII declarations.
     *
     * @var array<string, array{secrets: list<string>, pii: list<string>, pk?: list<string>}>
     */
    private const array TRACKED_TABLES = [
        'tenant_settings' => ['secrets' => [], 'pii' => [], 'pk' => ['key']],
        'users' => ['secrets' => ['password'], 'pii' => ['email', 'mobile']],
        'user_identifiers' => ['secrets' => [], 'pii' => ['value', 'value_normalised']],
        'streams' => ['secrets' => [], 'pii' => []],
        'institution' => ['secrets' => [], 'pii' => []],
        'departments' => ['secrets' => [], 'pii' => []],
        'programs' => ['secrets' => [], 'pii' => []],
        'regulations' => ['secrets' => [], 'pii' => []],
        'academic_years' => ['secrets' => [], 'pii' => []],
        'workshop_sections' => ['secrets' => [], 'pii' => []],
        'department_semester_governance_rules' => ['secrets' => [], 'pii' => []],
        'batches' => ['secrets' => [], 'pii' => []],
        'sub_batches' => ['secrets' => [], 'pii' => []],
        'roles' => ['secrets' => [], 'pii' => []],
        'permissions' => ['secrets' => [], 'pii' => []],
        'role_permission' => ['secrets' => [], 'pii' => [], 'pk' => ['role_id', 'permission_id']],
        'role_assignments' => ['secrets' => [], 'pii' => []],
        'delegation_rules' => ['secrets' => [], 'pii' => []],
        'staff_profiles' => ['secrets' => [], 'pii' => []],
        'staff_import_batches' => ['secrets' => [], 'pii' => []],
        'files' => ['secrets' => [], 'pii' => []],
    ];

    public function up(): void
    {
        foreach (self::TRACKED_TABLES as $table => $spec) {
            AuditTrigger::attach(
                table: $table,
                secretColumns: $spec['secrets'],
                piiColumns: $spec['pii'],
                pkColumns: $spec['pk'] ?? ['id'],
            );
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::TRACKED_TABLES) as $table) {
            AuditTrigger::detach($table);
        }
    }
};
