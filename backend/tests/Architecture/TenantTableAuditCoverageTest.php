<?php

declare(strict_types=1);

use App\Core\Audit\AuditTrigger;
use App\Core\Tenancy\Services\TenantProvisioner;
use App\Core\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Tenancy\TenancyTestHelper;

uses(TestCase::class, TenancyTestHelper::class);

test('every AuditTrigger::attach call explicitly declares both secretColumns and piiColumns', function (): void {
    $baseDir = dirname(__DIR__, 2);
    $migrationFiles = array_merge(
        glob($baseDir.'/database/migrations/tenant/*.php') ?: [],
        glob($baseDir.'/app/Modules/*/Database/Migrations/*.php') ?: [],
    );

    expect($migrationFiles)->not->toBeEmpty();

    foreach ($migrationFiles as $file) {
        $contents = file_get_contents($file);
        if ($contents === false || ! str_contains($contents, 'AuditTrigger::attach(')) {
            continue;
        }

        // Verify AuditTrigger::attach signature requires secretColumns and piiColumns
        $ref = new ReflectionMethod(AuditTrigger::class, 'attach');
        $params = [];
        foreach ($ref->getParameters() as $param) {
            $params[$param->getName()] = $param->isOptional();
        }

        expect($params['secretColumns'] ?? null)->toBeFalse()
            ->and($params['piiColumns'] ?? null)->toBeFalse();
    }
});

test('every entry in AuditTrigger::EXEMPT_TABLES has a concise one-line reason', function (): void {
    expect(AuditTrigger::EXEMPT_TABLES)->toHaveKey('student_import_rows');

    foreach (AuditTrigger::EXEMPT_TABLES as $table => $reason) {
        expect($table)->toBeString()->not->toBeEmpty()
            ->and($reason)->toBeString()->not->toBeEmpty()
            ->and($reason)->not->toContain("\n");
    }
});

test('every tenant table is either audit-tracked or explicitly exempt', function (): void {
    $this->purgeAllTenantDatabases();
    $provisioner = app(TenantProvisioner::class);
    $tenantContext = app(TenantContext::class);

    $tenant = $provisioner->provision('tenant_auditcov', 'Audit Coverage College', 'auditcov.test', 'cloud');
    $tenantContext->setTenant($tenant);

    $untracked = findUntrackedTenantTables();
    expect($untracked)->toBe([], 'Untracked tenant tables found: '.implode(', ', $untracked));

    // Negative check: an untracked table must be flagged by the coverage check
    DB::connection('tenant')->statement('CREATE TABLE tmp_untracked_audit_test (id char(26) primary key)');
    try {
        expect(findUntrackedTenantTables())->toContain('tmp_untracked_audit_test');
    } finally {
        DB::connection('tenant')->statement('DROP TABLE IF EXISTS tmp_untracked_audit_test');
        $tenantContext->forget();
    }
});

test('every attached audit trigger declares pkColumns that match the table real primary key', function (): void {
    $this->purgeAllTenantDatabases();
    $provisioner = app(TenantProvisioner::class);
    $tenantContext = app(TenantContext::class);

    $tenant = $provisioner->provision('tenant_auditpk', 'Audit PK College', 'auditpk.test', 'cloud');
    $tenantContext->setTenant($tenant);

    try {
        $conn = DB::connection('tenant');

        /** @var list<object{table_name: string, trigger_def: string}> $triggers */
        $triggers = $conn->select(
            "SELECT c.relname AS table_name, pg_get_triggerdef(t.oid) AS trigger_def
             FROM pg_trigger t
             JOIN pg_class c ON c.oid = t.tgrelid
             JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema()
               AND NOT t.tgisinternal
               AND t.tgname LIKE 'trg_audit_%'
             ORDER BY c.relname"
        );

        expect($triggers)->not->toBeEmpty();

        foreach ($triggers as $trigger) {
            expect(preg_match("/audit_row_change\('([^']*)'/", $trigger->trigger_def, $matches))->toBe(1);
            $declaredPk = array_values(array_filter(explode(',', $matches[1]), static fn (string $v): bool => $v !== ''));

            /** @var list<object{attname: string}> $realPkRows */
            $realPkRows = $conn->select(
                'SELECT a.attname
                 FROM pg_index i
                 JOIN pg_class c ON c.oid = i.indrelid
                 JOIN pg_namespace n ON n.oid = c.relnamespace
                 JOIN LATERAL unnest(i.indkey) WITH ORDINALITY AS k(attnum, ord) ON true
                 JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = k.attnum
                 WHERE n.nspname = current_schema()
                   AND c.relname = ?
                   AND i.indisprimary
                 ORDER BY k.ord',
                [$trigger->table_name]
            );

            $realPk = array_map(static fn (object $row): string => $row->attname, $realPkRows);

            expect($declaredPk)->toBe(
                $realPk,
                "Declared pkColumns on [{$trigger->table_name}] do not match real primary key."
            );
        }
    } finally {
        $tenantContext->forget();
    }
});

/**
 * @return list<string>
 */
function findUntrackedTenantTables(): array
{
    $conn = DB::connection('tenant');

    /** @var list<object{table_name: string}> $tables */
    $tables = $conn->select(
        "SELECT table_name
         FROM information_schema.tables
         WHERE table_schema = current_schema()
           AND table_type = 'BASE TABLE'
         ORDER BY table_name"
    );

    /** @var list<object{event_object_table: string}> $triggers */
    $triggers = $conn->select(
        "SELECT DISTINCT event_object_table
         FROM information_schema.triggers
         WHERE trigger_schema = current_schema()
           AND trigger_name LIKE 'trg_audit_%'"
    );

    $tracked = array_flip(array_map(static fn (object $row): string => $row->event_object_table, $triggers));
    $exempt = AuditTrigger::EXEMPT_TABLES;

    $untracked = [];
    foreach ($tables as $row) {
        $name = $row->table_name;
        if (isset($exempt[$name])) {
            continue;
        }
        if (preg_match('/^db_audit_events_\d{4}_\d{2}$/', $name) === 1) {
            continue;
        }
        if (! isset($tracked[$name])) {
            $untracked[] = $name;
        }
    }

    return $untracked;
}
