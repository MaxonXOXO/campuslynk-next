<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Core\Tenancy\Services\TenantProvisioner;
use App\Core\Tenancy\TenantContext;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use App\Modules\Organisation\Database\Seeders\KeralaPolytechnicProfileSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Feature\Tenancy\TenancyTestHelper;

uses(TenancyTestHelper::class);

beforeEach(function (): void {
    config(['app_profile.deploy_profile' => 'cloud']);
    $this->purgeAllTenantDatabases();
    $this->provisioner = app(TenantProvisioner::class);
    $this->tenantContext = app(TenantContext::class);
});

afterEach(function (): void {
    app(AuditContext::class)->forget();
    $this->tenantContext->forget();
    $this->purgeAllTenantDatabases();
});

it('never leaks transaction-local audit GUCs across PgBouncer pooled connections', function (): void {
    $tenant = $this->provisioner->provision('tenant_pg_audit_leak', 'PgBouncer Audit Leak', 'pgauditleak.test', 'cloud');
    $this->tenantContext->setTenant($tenant);
    app(KeralaPolytechnicProfileSeeder::class)->run();

    $admin = User::create([
        'type' => 'staff',
        'name' => 'PG Admin',
        'email' => 'admin@pgauditleak.test',
        'password' => Hash::make('StrongPass#2026!'),
        'must_change_password' => false,
        'status' => 'active',
    ]);
    $role = Role::where('key', 'super_admin')->firstOrFail();
    RoleAssignment::create([
        'user_id' => $admin->id,
        'role_id' => $role->id,
        'scope_type' => 'institution',
        'scope_id' => null,
        'scope_label' => 'i_'.$tenant->slug,
        'is_singleton' => false,
        'valid_from' => now(),
        'is_active' => true,
        'assigned_by_user_id' => $admin->id,
        'order_record' => 'PG Leak Test',
    ]);
    $token = $admin->createToken('pg-leak', ['*'], now()->addHour())->plainTextToken;

    // 1. Mutating HTTP request sets all 4 GUCs via set_config(..., true) through PgBouncer
    $res = $this->withHeaders([
        'Host' => 'pgauditleak.test',
        'Authorization' => "Bearer {$token}",
        'X-Request-Id' => 'pg-leak-req-001',
    ])->postJson('http://pgauditleak.test/api/v1/streams', [
        'name' => 'Leak Test Stream',
        'code' => 'LEAK',
    ]);
    $res->assertCreated();

    // 2. Simulate next worker request with NO AuditContext and a re-bootstrapped connection (reusing PgBouncer pool_size=1)
    app(AuditContext::class)->forget();
    $this->tenantContext->setTenant($tenant);

    $streamId2 = (string) Str::ulid();
    DB::connection('tenant')->transaction(function () use ($streamId2): void {
        $gucs = DB::connection('tenant')->selectOne(
            "SELECT
                NULLIF(current_setting('app.actor_user_id', true), '') AS actor,
                NULLIF(current_setting('app.impersonator_user_id', true), '') AS impersonator,
                NULLIF(current_setting('app.request_id', true), '') AS request_id,
                COALESCE(NULLIF(current_setting('app.source', true), ''), 'unattributed') AS source"
        );

        expect($gucs->actor)->toBeNull()
            ->and($gucs->impersonator)->toBeNull()
            ->and($gucs->request_id)->toBeNull()
            ->and($gucs->source)->toBe('unattributed');

        DB::connection('tenant')->insert(
            'INSERT INTO streams (id, name, code, scope_label, created_at, updated_at) VALUES (?, ?, ?, ?, now(), now())',
            [$streamId2, 'Unattributed Stream', 'UNAT', 'stream_unat']
        );
    });

    $audit = DB::connection('tenant')->selectOne(
        'SELECT actor_user_id, impersonator_user_id, request_id, source FROM db_audit_events WHERE table_name = ? AND row_pk = ?',
        ['streams', $streamId2]
    );
    expect($audit)->not->toBeNull()
        ->and($audit->actor_user_id)->toBeNull()
        ->and($audit->impersonator_user_id)->toBeNull()
        ->and($audit->request_id)->toBeNull()
        ->and($audit->source)->toBe('unattributed');
});
