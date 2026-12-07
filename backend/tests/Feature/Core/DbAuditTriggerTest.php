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

    $conn->insert('INSERT INTO streams (id, name, code, scope_label, created_at, updated_at) VALUES (?, ?, ?, ?, now(), now())', [
        $streamId,
        'Diploma',
        'DIP',
        'stream_dip',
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

    $conn->insert('INSERT INTO roles (id, key, name, scope_type, created_at, updated_at) VALUES (?, ?, ?, ?, now(), now())', [
        $roleId,
        'tmp_role',
        'Temp Role',
        'institution',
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

    // Null-byte escape in json column must not break audit_row_change() to_jsonb()
    $conn->insert('INSERT INTO tenant_settings (key, value, created_at, updated_at) VALUES (?, ?::json, now(), now())', [
        'null_byte_setting',
        '{"text":"admin\\u0000test"}',
    ]);

    $nullByteEvent = $conn->selectOne(
        'SELECT new_values FROM db_audit_events WHERE table_name = ? AND row_pk = ? ORDER BY id DESC LIMIT 1',
        ['tenant_settings', 'null_byte_setting']
    );
    expect($nullByteEvent)->not->toBeNull()
        ->and((string) $nullByteEvent->new_values)->toContain('admintest');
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

    $conn->insert('INSERT INTO streams (id, name, code, scope_label, created_at, updated_at) VALUES (?, ?, ?, ?, now(), now())', [
        $streamId,
        'Immutable Test',
        'IMM',
        'stream_imm',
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

        expect($ratio)->toBeLessThan(3.0);
    } finally {
        $conn->statement('DROP TABLE IF EXISTS tmp_bench_baseline');
        $conn->statement('DROP TABLE IF EXISTS tmp_bench_audited');
    }
});

test('user_identifiers masks mobile and email values while keeping registration_number unmasked', function (): void {
    $conn = DB::connection('tenant');
    $userId = (string) Str::ulid();
    $mobileId = (string) Str::ulid();
    $regId = (string) Str::ulid();

    $conn->insert(
        'INSERT INTO users (id, type, name, email, mobile, password, must_change_password, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, false, ?, now(), now())',
        [$userId, 'staff', 'Test Faculty', 'faculty@college.edu', '9876543210', 'hashed-secret', 'active']
    );

    $conn->insert(
        'INSERT INTO user_identifiers (id, user_id, kind, value, value_normalised, created_at, updated_at) VALUES (?, ?, ?, ?, ?, now(), now())',
        [$mobileId, $userId, 'mobile', '9876543210', '9876543210']
    );

    $conn->update(
        'UPDATE user_identifiers SET value = ?, value_normalised = ?, updated_at = now() WHERE id = ?',
        ['9876500001', '9876500001', $mobileId]
    );

    $conn->insert(
        'INSERT INTO user_identifiers (id, user_id, kind, value, value_normalised, created_at, updated_at) VALUES (?, ?, ?, ?, ?, now(), now())',
        [$regId, $userId, 'registration_number', 'REG2026001', 'REG2026001']
    );

    $mobileEvents = $conn->select(
        'SELECT operation, old_values, new_values FROM db_audit_events WHERE table_name = ? AND row_pk = ? ORDER BY id ASC',
        ['user_identifiers', $mobileId]
    );

    expect($mobileEvents)->toHaveCount(2);

    $insertVals = json_decode((string) $mobileEvents[0]->new_values, true);
    expect($insertVals['value'])->toBe('***3210')
        ->and($insertVals['value_normalised'])->toBe('***3210')
        ->and((string) $mobileEvents[0]->new_values)->not->toContain('9876543210');

    $updateOld = json_decode((string) $mobileEvents[1]->old_values, true);
    $updateNew = json_decode((string) $mobileEvents[1]->new_values, true);
    expect($updateOld['value'])->toBe('***3210')
        ->and($updateNew['value'])->toBe('***0001')
        ->and($updateNew['value_normalised'])->toBe('***0001')
        ->and((string) $mobileEvents[1]->old_values)->not->toContain('9876543210')
        ->and((string) $mobileEvents[1]->new_values)->not->toContain('9876500001');

    $regEvent = $conn->selectOne(
        'SELECT new_values FROM db_audit_events WHERE table_name = ? AND row_pk = ? ORDER BY id DESC LIMIT 1',
        ['user_identifiers', $regId]
    );
    $regVals = json_decode((string) $regEvent->new_values, true);
    expect($regVals['value'])->toBe('REG2026001')
        ->and($regVals['value_normalised'])->toBe('REG2026001');
});

test('smoke test: insert, update, and delete on every tracked table fires the audit trigger', function (): void {
    $conn = DB::connection('tenant');

    $streamId = (string) Str::ulid();
    $instId = (string) Str::ulid();
    $deptId = (string) Str::ulid();
    $genDeptId = (string) Str::ulid();
    $programId = (string) Str::ulid();
    $regId = (string) Str::ulid();
    $ayId = (string) Str::ulid();
    $wsId = (string) Str::ulid();
    $govId = (string) Str::ulid();
    $batchId = (string) Str::ulid();
    $subBatchId = (string) Str::ulid();
    $userId = (string) Str::ulid();
    $identId = (string) Str::ulid();
    $roleId = (string) Str::ulid();
    $permId = (string) Str::ulid();
    $assignId = (string) Str::ulid();
    $delegId = (string) Str::ulid();
    $staffProfileId = (string) Str::ulid();
    $importBatchId = (string) Str::ulid();
    $fileId = (string) Str::ulid();

    // 1. INSERTS in FK-safe order
    $conn->insert('INSERT INTO tenant_settings (key, value, created_at, updated_at) VALUES (?, ?::json, now(), now())', ['smoke_key', '"v1"']);
    $conn->insert('INSERT INTO streams (id, name, code, scope_label, created_at, updated_at) VALUES (?, ?, ?, ?, now(), now())', [$streamId, 'Smoke Stream', 'SMK', 'stream_smk']);
    $conn->insert('INSERT INTO institution (id, name, code, scope_label, created_at, updated_at) VALUES (?, ?, ?, ?, now(), now())', [$instId, 'Smoke Inst', 'SMKI', 'inst_smk']);
    $conn->insert('INSERT INTO departments (id, code, name, stream_id, kind, is_active, scope_label, created_at, updated_at) VALUES (?, ?, ?, ?, ?, true, ?, now(), now())', [$deptId, 'SMKD', 'Smoke Dept', $streamId, 'academic', 'dept_smk']);
    $conn->insert('INSERT INTO departments (id, code, name, stream_id, kind, is_active, scope_label, created_at, updated_at) VALUES (?, ?, ?, ?, ?, true, ?, now(), now())', [$genDeptId, 'SMKG', 'Smoke Gen', $streamId, 'general', 'dept_smkg']);
    $conn->insert('INSERT INTO programs (id, department_id, code, name, duration_semesters, scope_label, created_at, updated_at) VALUES (?, ?, ?, ?, 6, ?, now(), now())', [$programId, $deptId, 'SMKP', 'Smoke Prog', 'prog_smk']);
    $conn->insert('INSERT INTO regulations (id, code, name, effective_from_year, config_json, created_at, updated_at) VALUES (?, ?, ?, 2021, ?::jsonb, now(), now())', [$regId, 'REV2021', 'Smoke Reg', '{}']);
    $conn->insert('INSERT INTO academic_years (id, label, start_date, end_date, is_current, created_at, updated_at) VALUES (?, ?, ?, ?, false, now(), now())', [$ayId, '2026-27-smk', '2026-06-01', '2027-05-31']);
    $conn->insert('INSERT INTO workshop_sections (id, code, name, scope_label, created_at, updated_at) VALUES (?, ?, ?, ?, now(), now())', [$wsId, 'SMKW', 'Smoke WS', 'ws_smk']);
    $conn->insert('INSERT INTO department_semester_governance (id, home_department_id, semester_from, semester_to, managing_department_id, created_at, updated_at) VALUES (?, ?, 1, 2, ?, now(), now())', [$govId, $deptId, $genDeptId]);
    $conn->insert("INSERT INTO batches (id, program_id, home_department_id, managing_department_id, academic_year_id, regulation_id, name, entry_type, current_semester, status, scope_label, home_path, managing_path, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'regular', 1, 'active', ?, 'inst_smk.dept_smk'::ltree, 'inst_smk.dept_smkg'::ltree, now(), now())", [$batchId, $programId, $deptId, $genDeptId, $ayId, $regId, 'Smoke Batch', 'batch_smk']);
    $conn->insert("INSERT INTO sub_batches (id, batch_id, kind, name, scope_label, home_path, managing_path, created_at, updated_at) VALUES (?, ?, 'lab', ?, ?, 'inst_smk.dept_smk.batch_smk'::ltree, 'inst_smk.dept_smkg.batch_smk'::ltree, now(), now())", [$subBatchId, $batchId, 'Lab A', 'sb_smk']);
    $conn->insert('INSERT INTO users (id, type, name, email, mobile, password, must_change_password, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, false, ?, now(), now())', [$userId, 'staff', 'Smoke User', 'smoke@test.edu', '9111111111', 'secret', 'active']);
    $conn->insert('INSERT INTO user_identifiers (id, user_id, kind, value, value_normalised, created_at, updated_at) VALUES (?, ?, ?, ?, ?, now(), now())', [$identId, $userId, 'email', 'smoke@test.edu', 'smoke@test.edu']);
    $conn->insert('INSERT INTO roles (id, key, name, scope_type, created_at, updated_at) VALUES (?, ?, ?, ?, now(), now())', [$roleId, 'smoke_role', 'Smoke Role', 'institution']);
    $conn->insert('INSERT INTO permissions (id, key, name, module, created_at, updated_at) VALUES (?, ?, ?, ?, now(), now())', [$permId, 'smoke.item.view', 'Smoke Perm', 'identity']);
    $conn->insert('INSERT INTO role_permission (role_id, permission_id, created_at, updated_at) VALUES (?, ?, now(), now())', [$roleId, $permId]);
    $conn->insert('INSERT INTO role_assignments (id, user_id, role_id, scope_type, scope_id, scope_label, is_singleton, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, false, true, now(), now())', [$assignId, $userId, $roleId, 'institution', $instId, 'inst_smk']);
    $conn->insert('INSERT INTO delegation_rules (id, assigner_role_key, assignee_role_key, scope_constraint, requires_order_record, created_at, updated_at) VALUES (?, ?, ?, ?, false, now(), now())', [$delegId, 'principal', 'smoke_role', 'same_department']);
    $conn->insert('INSERT INTO staff_profiles (id, user_id, requested_department_id, designation, employee_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, now(), now())', [$staffProfileId, $userId, $deptId, 'Lecturer', 'EMP-SMK']);
    $conn->insert('INSERT INTO staff_import_batches (id, uploaded_by_user_id, filename, file_hash, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, now(), now())', [$importBatchId, $userId, 'smoke.csv', str_repeat('a', 64), 'previewed']);
    $conn->insert('INSERT INTO files (id, owner_type, owner_id, category, disk, path, original_name, mime_type, size_bytes, checksum_sha256, visibility, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 128, ?, ?, ?, now(), now())', [$fileId, 'user', $userId, 'avatar', 'local', 'smoke/avatar.png', 'avatar.png', 'image/png', str_repeat('b', 64), 'private', $userId]);

    // 2. UPDATES across all 21 tracked tables
    $conn->update('UPDATE tenant_settings SET value = ?::json WHERE key = ?', ['"v2"', 'smoke_key']);
    $conn->update('UPDATE streams SET name = ? WHERE id = ?', ['Smoke Stream 2', $streamId]);
    $conn->update('UPDATE institution SET name = ? WHERE id = ?', ['Smoke Inst 2', $instId]);
    $conn->update('UPDATE departments SET name = ? WHERE id = ?', ['Smoke Dept 2', $deptId]);
    $conn->update('UPDATE programs SET name = ? WHERE id = ?', ['Smoke Prog 2', $programId]);
    $conn->update('UPDATE regulations SET name = ? WHERE id = ?', ['Smoke Reg 2', $regId]);
    $conn->update('UPDATE academic_years SET label = ? WHERE id = ?', ['2026-27-smk2', $ayId]);
    $conn->update('UPDATE workshop_sections SET name = ? WHERE id = ?', ['Smoke WS 2', $wsId]);
    $conn->update('UPDATE department_semester_governance SET semester_to = 3 WHERE id = ?', [$govId]);
    $conn->update('UPDATE batches SET name = ? WHERE id = ?', ['Smoke Batch 2', $batchId]);
    $conn->update('UPDATE sub_batches SET name = ? WHERE id = ?', ['Lab B', $subBatchId]);
    $conn->update('UPDATE users SET name = ? WHERE id = ?', ['Smoke User 2', $userId]);
    $conn->update('UPDATE user_identifiers SET value = ? WHERE id = ?', ['smoke2@test.edu', $identId]);
    $conn->update('UPDATE roles SET name = ? WHERE id = ?', ['Smoke Role 2', $roleId]);
    $conn->update('UPDATE permissions SET name = ? WHERE id = ?', ['Smoke Perm 2', $permId]);
    $conn->update('UPDATE role_permission SET updated_at = now() + interval \'1 second\' WHERE role_id = ? AND permission_id = ?', [$roleId, $permId]);
    $conn->update('UPDATE role_assignments SET order_record = ? WHERE id = ?', ['GO-1', $assignId]);
    $conn->update('UPDATE delegation_rules SET requires_order_record = true WHERE id = ?', [$delegId]);
    $conn->update('UPDATE staff_profiles SET designation = ? WHERE id = ?', ['Senior Lecturer', $staffProfileId]);
    $conn->update('UPDATE staff_import_batches SET status = ? WHERE id = ?', ['committed', $importBatchId]);
    $conn->update('UPDATE files SET original_name = ? WHERE id = ?', ['avatar2.png', $fileId]);

    // 3. DELETES in reverse FK-safe order
    $conn->delete('DELETE FROM files WHERE id = ?', [$fileId]);
    $conn->delete('DELETE FROM staff_import_batches WHERE id = ?', [$importBatchId]);
    $conn->delete('DELETE FROM staff_profiles WHERE id = ?', [$staffProfileId]);
    $conn->delete('DELETE FROM delegation_rules WHERE id = ?', [$delegId]);
    $conn->delete('DELETE FROM role_assignments WHERE id = ?', [$assignId]);
    $conn->delete('DELETE FROM role_permission WHERE role_id = ? AND permission_id = ?', [$roleId, $permId]);
    $conn->delete('DELETE FROM permissions WHERE id = ?', [$permId]);
    $conn->delete('DELETE FROM roles WHERE id = ?', [$roleId]);
    $conn->delete('DELETE FROM user_identifiers WHERE id = ?', [$identId]);
    $conn->delete('DELETE FROM users WHERE id = ?', [$userId]);
    $conn->delete('DELETE FROM sub_batches WHERE id = ?', [$subBatchId]);
    $conn->delete('DELETE FROM batches WHERE id = ?', [$batchId]);
    $conn->delete('DELETE FROM department_semester_governance WHERE id = ?', [$govId]);
    $conn->delete('DELETE FROM workshop_sections WHERE id = ?', [$wsId]);
    $conn->delete('DELETE FROM academic_years WHERE id = ?', [$ayId]);
    $conn->delete('DELETE FROM regulations WHERE id = ?', [$regId]);
    $conn->delete('DELETE FROM programs WHERE id = ?', [$programId]);
    $conn->delete('DELETE FROM departments WHERE id = ?', [$deptId]);
    $conn->delete('DELETE FROM departments WHERE id = ?', [$genDeptId]);
    $conn->delete('DELETE FROM institution WHERE id = ?', [$instId]);
    $conn->delete('DELETE FROM streams WHERE id = ?', [$streamId]);
    $conn->delete('DELETE FROM tenant_settings WHERE key = ?', ['smoke_key']);

    $expectedTables = [
        'tenant_settings', 'streams', 'institution', 'departments', 'programs',
        'regulations', 'academic_years', 'workshop_sections', 'department_semester_governance',
        'batches', 'sub_batches', 'users', 'user_identifiers', 'roles', 'permissions',
        'role_permission', 'role_assignments', 'delegation_rules', 'staff_profiles',
        'staff_import_batches', 'files',
    ];

    foreach ($expectedTables as $table) {
        $ops = $conn->select(
            'SELECT DISTINCT operation FROM db_audit_events WHERE table_name = ?',
            [$table]
        );
        $opNames = array_map(static fn (object $row): string => $row->operation, $ops);
        expect($opNames)->toContain('INSERT')
            ->and($opNames)->toContain('UPDATE')
            ->and($opNames)->toContain('DELETE');
    }
});
