<?php

declare(strict_types=1);

use App\Core\Audit\AuditPartitionManager;
use App\Core\Audit\AuditTrigger;
use App\Core\Tenancy\Services\TenantProvisioner;
use App\Core\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Tenancy\TenancyTestHelper;

uses(TenancyTestHelper::class);

beforeEach(function (): void {
    $this->purgeAllTenantDatabases();
    $this->provisioner = app(TenantProvisioner::class);
    $this->tenantContext = app(TenantContext::class);

    $this->tenant = $this->provisioner->provision('tenant_audittrig', 'Audit Trigger College', 'audittrig.test', 'cloud');
    $this->tenantContext->setTenant($this->tenant);
});

afterEach(function (): void {
    $this->tenantContext->forget();
});

test('raw SQL INSERT, UPDATE, DELETE are captured with unattributed source and changed_fields', function (): void {
    $conn = DB::connection('tenant');
    $streamId = (string) Str::ulid();

    $conn->insert('INSERT INTO streams (id, name, code, created_at, updated_at) VALUES (?, ?, ?, now(), now())', [
        $streamId,
        'Diploma',
        'DIP',
    ]);

    $conn->update('UPDATE streams SET name = ?, updated_at = now() WHERE id = ?', [
        'Diploma Updated',
        $streamId,
    ]);

    // No-op update must not emit an audit row
    $conn->update('UPDATE streams SET name = ? WHERE id = ?', [
        'Diploma Updated',
        $streamId,
    ]);

    $conn->delete('DELETE FROM streams WHERE id = ?', [$streamId]);

    $events = $conn->select(
        'SELECT operation, row_pk, actor_user_id, impersonator_user_id, request_id, source, old_values, new_values, changed_fields
         FROM db_audit_events
         WHERE table_name = ? AND row_pk = ?
         ORDER BY id ASC',
        ['streams', $streamId]
    );

    expect($events)->toHaveCount(3);

    expect($events[0]->operation)->toBe('INSERT')
        ->and($events[0]->source)->toBe('unattributed')
        ->and($events[0]->actor_user_id)->toBeNull()
        ->and($events[0]->impersonator_user_id)->toBeNull()
        ->and($events[0]->old_values)->toBeNull();

    $insertNew = json_decode((string) $events[0]->new_values, true);
    expect($insertNew['name'])->toBe('Diploma');

    expect($events[1]->operation)->toBe('UPDATE')
        ->and($events[1]->source)->toBe('unattributed');
    $updateOld = json_decode((string) $events[1]->old_values, true);
    $updateNew = json_decode((string) $events[1]->new_values, true);
    expect($updateOld['name'])->toBe('Diploma')
        ->and($updateNew['name'])->toBe('Diploma Updated')
        ->and((string) $events[1]->changed_fields)->toContain('name');

    expect($events[2]->operation)->toBe('DELETE')
        ->and($events[2]->new_values)->toBeNull();
});

test('composite PK and non-id PK tables record deterministic row_pk', function (): void {
    $conn = DB::connection('tenant');
    $roleId = (string) Str::ulid();
    $permId = (string) Str::ulid();

    $conn->insert('INSERT INTO roles (id, key, name, is_system, created_at, updated_at) VALUES (?, ?, ?, false, now(), now())', [
        $roleId,
        'tmp_role',
        'Temp Role',
    ]);
    $conn->insert('INSERT INTO permissions (id, key, name, module, created_at, updated_at) VALUES (?, ?, ?, ?, now(), now())', [
        $permId,
        'tmp.perm.view',
        'Temp View',
        'identity',
    ]);
    $conn->insert('INSERT INTO role_permission (role_id, permission_id, created_at, updated_at) VALUES (?, ?, now(), now())', [
        $roleId,
        $permId,
    ]);

    $pivotEvent = $conn->selectOne(
        'SELECT row_pk FROM db_audit_events WHERE table_name = ? AND operation = ? ORDER BY id DESC LIMIT 1',
        ['role_permission', 'INSERT']
    );

    expect($pivotEvent)->not->toBeNull()
        ->and($pivotEvent->row_pk)->toBe("role_id={$roleId}|permission_id={$permId}");

    $conn->insert('INSERT INTO tenant_settings (key, value, created_at, updated_at) VALUES (?, ?::json, now(), now())', [
        'institution_timezone',
        '"Asia/Kolkata"',
    ]);

    $settingEvent = $conn->selectOne(
        'SELECT row_pk, new_values FROM db_audit_events WHERE table_name = ? AND row_pk = ? ORDER BY id DESC LIMIT 1',
        ['tenant_settings', 'institution_timezone']
    );

    expect($settingEvent)->not->toBeNull()
        ->and($settingEvent->row_pk)->toBe('institution_timezone');
});

test('redaction scrubs secrets, masks mobile/email, marks dob/address as changed, and redacts secret tenant_settings', function (): void {
    $conn = DB::connection('tenant');

    // 1. Secret tenant_settings key
    $conn->insert('INSERT INTO tenant_settings (key, value, created_at, updated_at) VALUES (?, ?::json, now(), now())', [
        'webhook_secret',
        '"super-secret-value"',
    ]);
    $conn->update('UPDATE tenant_settings SET value = ?::json WHERE key = ?', [
        '"rotated-secret-value"',
        'webhook_secret',
    ]);

    $secretEvents = $conn->select(
        'SELECT operation, new_values FROM db_audit_events WHERE table_name = ? AND row_pk = ? ORDER BY id ASC',
        ['tenant_settings', 'webhook_secret']
    );
    expect($secretEvents)->toHaveCount(2);
    foreach ($secretEvents as $ev) {
        $vals = json_decode((string) $ev->new_values, true);
        expect($vals['value'])->toBe('[REDACTED]');
    }

    // 2. Per-table PII + secret declarations (no hashing)
    $conn->statement('CREATE TABLE tmp_pii_records (id char(26) primary key, api_key text, mobile text, email text, dob date, address text, note text)');
    AuditTrigger::attach('tmp_pii_records', secretColumns: ['api_key'], piiColumns: ['mobile', 'email', 'dob', 'address']);

    try {
        $rowId = (string) Str::ulid();
        $longNote = str_repeat('x', 2500);

        $conn->insert(
            'INSERT INTO tmp_pii_records (id, api_key, mobile, email, dob, address, note) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$rowId, 'sk_live_123456', '9876543210', 'student@college.edu', '2005-04-12', '12 MG Road, Kochi', $longNote]
        );

        $event = $conn->selectOne(
            'SELECT new_values FROM db_audit_events WHERE table_name = ? AND row_pk = ? ORDER BY id DESC LIMIT 1',
            ['tmp_pii_records', $rowId]
        );

        $newVals = json_decode((string) $event->new_values, true);
        expect($newVals['api_key'])->toBe('[REDACTED]')
            ->and($newVals['mobile'])->toBe('***3210')
            ->and($newVals['email'])->toBe('***.edu')
            ->and($newVals['dob'])->toBe('[CHANGED]')
            ->and($newVals['address'])->toBe('[CHANGED]')
            ->and((string) $newVals['note'])->toStartWith('[TRUNCATED:');
    } finally {
        $conn->statement('DROP TABLE IF EXISTS tmp_pii_records');
    }
});

test('db_audit_events is append-only against UPDATE and DELETE on partitioned rows', function (): void {
    $conn = DB::connection('tenant');
    $streamId = (string) Str::ulid();

    $conn->insert('INSERT INTO streams (id, name, code, created_at, updated_at) VALUES (?, ?, ?, now(), now())', [
        $streamId,
        'Immutable Test',
        'IMM',
    ]);

    expect(fn () => $conn->update("UPDATE db_audit_events SET source = 'tampered' WHERE row_pk = ?", [$streamId]))
        ->toThrow(QueryException::class);

    expect(fn () => $conn->delete('DELETE FROM db_audit_events WHERE row_pk = ?', [$streamId]))
        ->toThrow(QueryException::class);
});

test('tenant provisioning creates initial partitions and audit:maintain-partitions succeeds across tenants', function (): void {
    $conn = DB::connection('tenant');

    expect(AuditPartitionManager::leadTimeMonths($conn))->toBeGreaterThanOrEqual(3);

    $exitCode = Artisan::call('audit:maintain-partitions');
    expect($exitCode)->toBe(0);
});

test('1000-row bulk insert overhead stays within acceptable ratio versus untracked baseline', function (): void {
    $conn = DB::connection('tenant');
    $conn->statement('CREATE TABLE tmp_bench_baseline (id int primary key, label text)');
    $conn->statement('CREATE TABLE tmp_bench_audited (id int primary key, label text)');
    AuditTrigger::attach('tmp_bench_audited', secretColumns: [], piiColumns: []);

    try {
        $startBase = hrtime(true);
        $conn->transaction(function () use ($conn): void {
            for ($i = 1; $i <= 1000; $i++) {
                $conn->insert('INSERT INTO tmp_bench_baseline (id, label) VALUES (?, ?)', [$i, "row-{$i}"]);
            }
        });
        $baseMs = (hrtime(true) - $startBase) / 1_000_000;

        $startAudit = hrtime(true);
        $conn->transaction(function () use ($conn): void {
            for ($i = 1; $i <= 1000; $i++) {
                $conn->insert('INSERT INTO tmp_bench_audited (id, label) VALUES (?, ?)', [$i, "row-{$i}"]);
            }
        });
        $auditMs = (hrtime(true) - $startAudit) / 1_000_000;

        $ratio = $auditMs / max($baseMs, 1.0);
        fwrite(STDOUT, sprintf("\n[Audit Overhead 1000 rows] baseline=%.2fms audited=%.2fms ratio=%.2fx\n", $baseMs, $auditMs, $ratio));

        expect($ratio)->toBeLessThan(15.0);
    } finally {
        $conn->statement('DROP TABLE IF EXISTS tmp_bench_baseline');
        $conn->statement('DROP TABLE IF EXISTS tmp_bench_audited');
    }
});
