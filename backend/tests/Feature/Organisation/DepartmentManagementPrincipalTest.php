<?php

declare(strict_types=1);

namespace Tests\Feature\Organisation;

use App\Core\Modules\ModuleRegistry;
use App\Core\Tenancy\Services\TenantProvisioner;
use App\Core\Tenancy\TenantContext;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Tenancy\TenancyTestHelper;

uses(TenancyTestHelper::class);

beforeEach(function () {
    $this->purgeAllTenantDatabases();
    $this->provisioner = app(TenantProvisioner::class);
    $this->tenantContext = app(TenantContext::class);
});

afterEach(function () {
    $this->purgeAllTenantDatabases();
});

it('allows Principal to create streams and create, update (including code), and delete departments', function () {
    config(['app_profile.deploy_profile' => 'cloud']);

    $tenant = $this->provisioner->provision('tenant_dept_mgr', 'Dept Mgr Poly', 'deptmgr.test', 'cloud');
    $this->tenantContext->setTenant($tenant);

    try {
        app(ModuleRegistry::class)->seed('baseline');

        $principal = User::create([
            'type' => 'staff',
            'name' => 'Principal',
            'email' => 'principal@deptmgr.test',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
            'must_change_password' => false,
        ]);
        $principalRole = Role::where('key', 'principal')->firstOrFail();
        RoleAssignment::create([
            'user_id' => $principal->id,
            'role_id' => $principalRole->id,
            'scope_type' => 'institution',
            'scope_label' => 'i_tenant_dept_mgr',
            'is_singleton' => true,
            'is_active' => true,
        ]);

        $token = $principal->createToken('principal_token')->plainTextToken;

        // 1. Principal creates a stream
        $streamRes = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson('http://deptmgr.test/api/v1/streams', [
                'code' => 'SF',
                'name' => 'Self Financing',
            ])
            ->assertStatus(201);

        $streamId = (string) $streamRes->json('data.id');

        // 2. Principal creates a general department under that stream
        $deptRes = $this->app['auth']->forgetGuards() ?? null;
        $deptRes = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson('http://deptmgr.test/api/v1/departments', [
                'stream_id' => $streamId,
                'code' => 'GEN_SF',
                'name' => 'General Department (SF)',
                'kind' => 'general',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.code', 'GEN_SF');

        $deptId = (string) $deptRes->json('data.id');

        // 3. Principal updates department name and code
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->putJson("http://deptmgr.test/api/v1/departments/{$deptId}", [
                'code' => 'GEN_SELF',
                'name' => 'General Studies (SF)',
                'kind' => 'general',
            ])
            ->assertOk()
            ->assertJsonPath('data.code', 'GEN_SELF')
            ->assertJsonPath('data.name', 'General Studies (SF)');

        // 4. Principal deletes unused department
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->deleteJson("http://deptmgr.test/api/v1/departments/{$deptId}")
            ->assertOk();
    } finally {
        $this->tenantContext->forget();
    }
});

