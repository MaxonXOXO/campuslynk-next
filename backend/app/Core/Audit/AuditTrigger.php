<?php

declare(strict_types=1);

namespace App\Core\Audit;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class AuditTrigger
{
    /**
     * Tables explicitly exempt from DB change-tracking triggers.
     *
     * Every entry MUST include a concise one-line reason.
     *
     * @var array<string, string>
     */
    public const array EXEMPT_TABLES = [
        'db_audit_events' => 'Audit event log itself; self-auditing causes infinite recursion.',
        'db_audit_events_default' => 'Default partition child of db_audit_events.',
        'migrations' => 'Framework schema migration ledger, not domain data.',
        'personal_access_tokens' => 'High-churn Sanctum token hashes; token lifecycle is audited in activity_log.',
        'activity_log' => 'Append-only application audit log; redundant with DB triggers.',
        'staff_import_rows' => 'Ephemeral staging rows for staff bulk import preview; committed records are audited on users and staff_profiles.',
        'student_import_rows' => 'Ephemeral staging rows for student bulk import preview; committed records are audited on users, students, and batch_enrollments.',
        'jobs' => 'Transient framework queue payload table.',
        'failed_jobs' => 'Transient framework failed queue job table.',
        'job_batches' => 'Transient framework job batch metadata table.',
        'cache' => 'Transient framework cache store.',
        'cache_locks' => 'Transient framework distributed lock store.',
    ];

    /**
     * Attach the row-level audit trigger to a tenant table.
     *
     * Both $secretColumns and $piiColumns are required explicitly per table
     * (empty array is valid; omitting either is a compile/type error).
     *
     * @param  list<string>  $secretColumns
     * @param  list<string>  $piiColumns
     * @param  list<string>  $pkColumns
     */
    public static function attach(
        string $table,
        array $secretColumns,
        array $piiColumns,
        array $pkColumns = ['id'],
        string $connection = 'tenant',
    ): void {
        self::assertSafeIdentifier($table);

        if ($pkColumns === []) {
            throw new InvalidArgumentException("pkColumns cannot be empty for table [{$table}].");
        }

        foreach (array_merge($pkColumns, $secretColumns, $piiColumns) as $column) {
            self::assertSafeIdentifier($column);
        }

        $triggerName = 'trg_audit_'.$table;
        self::assertSafeIdentifier($triggerName);

        $pkCsv = implode(',', $pkColumns);
        $secretCsv = implode(',', $secretColumns);
        $piiCsv = implode(',', $piiColumns);

        $db = DB::connection($connection);
        $db->statement("DROP TRIGGER IF EXISTS \"{$triggerName}\" ON \"{$table}\"");
        $db->statement(
            "CREATE TRIGGER \"{$triggerName}\" ".
            "AFTER INSERT OR UPDATE OR DELETE ON \"{$table}\" ".
            'FOR EACH ROW '.
            "EXECUTE FUNCTION audit_row_change('{$pkCsv}', '{$secretCsv}', '{$piiCsv}')"
        );
    }

    /**
     * Detach the row-level audit trigger from a tenant table.
     */
    public static function detach(string $table, string $connection = 'tenant'): void
    {
        self::assertSafeIdentifier($table);
        $triggerName = 'trg_audit_'.$table;
        self::assertSafeIdentifier($triggerName);

        DB::connection($connection)->statement("DROP TRIGGER IF EXISTS \"{$triggerName}\" ON \"{$table}\"");
    }

    private static function assertSafeIdentifier(string $identifier): void
    {
        if (preg_match('/^[a-z_][a-z0-9_]*$/', $identifier) !== 1) {
            throw new InvalidArgumentException("Invalid SQL identifier [{$identifier}] for audit trigger.");
        }
    }
}
