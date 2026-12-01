<?php

declare(strict_types=1);

namespace Tests\Feature\Organisation;

use App\Core\Modules\ModuleRegistry;
use App\Core\Tenancy\Services\TenantProvisioner;
use App\Core\Tenancy\TenantContext;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use App\Modules\Organisation\Actions\CreateBatchAction;
use App\Modules\Organisation\Actions\CreateProgramAction;
use App\Modules\Organisation\Database\Seeders\KeralaPolytechnicProfileSeeder;
use App\Modules\Organisation\Models\AcademicYear;
use App\Modules\Organisation\Models\Department;
use App\Modules\Organisation\Models\Program;
use App\Modules\Organisation\Models\Regulation;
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

it('creates a curriculum regulation via POST /api/v1/regulations and rejects duplicate codes', function () {
    config(['app_profile.deploy_profile' => 'cloud']);

    $tenant = $this->provisioner->provision('tenant_base_regs', 'Base Regs Poly', 'baseregs.test', 'cloud');
    $this->tenantContext->setTenant($tenant);

    try {
        app(ModuleRegistry::class)->seed('baseline');

        $principal = User::create([
            'type' => 'staff',
            'name' => 'Principal',
            'email' => 'principal@baseregs.test',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
            'must_change_password' => false,
        ]);
        $principalRole = Role::where('key', 'principal')->firstOrFail();
        RoleAssignment::create([
            'user_id' => $principal->id,
            'role_id' => $principalRole->id,
            'scope_type' => 'institution',
            'scope_label' => 'i_base',
            'is_singleton' => true,
            'is_active' => true,
        ]);

        $token = $principal->createToken('principal_token')->plainTextToken;

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson('http://baseregs.test/api/v1/regulations', [
                'code' => 'REV2026',
                'name' => 'Revision 2026',
                'effective_from_year' => 2026,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.code', 'REV2026');

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson('http://baseregs.test/api/v1/regulations', [
                'code' => 'REV2026',
                'name' => 'Duplicate Revision',
                'effective_from_year' => 2026,
            ])
            ->assertStatus(422);
    } finally {
        $this->tenantContext->forget();
    }
});

it('deletes an unused program, blocks deleting a program with batches (409), and enforces scope (403)', function () {
    config(['app_profile.deploy_profile' => 'cloud']);

    $tenant = $this->provisioner->provision('tenant_prog_del', 'Prog Del Poly', 'progdel.test', 'cloud');
    $this->tenantContext->setTenant($tenant);

    try {
        app(KeralaPolytechnicProfileSeeder::class)->run();

        $principal = User::create([
            'type' => 'staff',
            'name' => 'Principal',
            'email' => 'principal@progdel.test',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
            'must_change_password' => false,
        ]);
        $principalRole = Role::where('key', 'principal')->firstOrFail();
        RoleAssignment::create([
            'user_id' => $principal->id,
            'role_id' => $principalRole->id,
            'scope_type' => 'institution',
            'scope_label' => 'i_carmel',
            'is_singleton' => true,
            'is_active' => true,
        ]);

        $meHod = User::create([
            'type' => 'staff',
            'name' => 'ME HOD',
            'email' => 'me.hod@progdel.test',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
            'must_change_password' => false,
        ]);
        $hodRole = Role::where('key', 'hod')->firstOrFail();
        RoleAssignment::create([
            'user_id' => $meHod->id,
            'role_id' => $hodRole->id,
            'scope_type' => 'department',
            'scope_label' => 'd_me',
            'is_singleton' => true,
            'is_active' => true,
        ]);

        $deptCE = Department::where('code', 'CE')->firstOrFail();
        $acadYear = AcademicYear::where('label', '2026-27')->firstOrFail();
        $reg2021 = Regulation::where('code', 'REV2021')->firstOrFail();

        /** @var CreateProgramAction $createProgram */
        $createProgram = app(CreateProgramAction::class);
        $unusedProgram = $createProgram->execute($deptCE->id, 'TEMP1', 'Temporary Program', 6);
        $usedProgram = Program::where('code', 'DCE')->firstOrFail();

        /** @var CreateBatchAction $createBatch */
        $createBatch = app(CreateBatchAction::class);
        $createBatch->execute($usedProgram->id, $deptCE->id, $acadYear->id, $reg2021->id, 'CE 2026-2029', 'regular', 1);

        $principalToken = $principal->createToken('principal_token')->plainTextToken;
        $meHodToken = $meHod->createToken('me_hod_token')->plainTextToken;

        // 1. Out-of-scope ME HOD cannot delete CE program -> 403
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$meHodToken}"])
            ->deleteJson("http://progdel.test/api/v1/programs/{$unusedProgram->id}")
            ->assertStatus(403)
            ->assertHeader('Content-Type', 'application/problem+json');

        // 2. Principal cannot delete program referenced by a batch -> 409 Conflict
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->deleteJson("http://progdel.test/api/v1/programs/{$usedProgram->id}")
            ->assertStatus(409)
            ->assertHeader('Content-Type', 'application/problem+json');

        // 3. Principal deletes unused program -> 200
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->deleteJson("http://progdel.test/api/v1/programs/{$unusedProgram->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.message', 'Program deleted successfully.');

        $this->tenantContext->setTenant($tenant);
        expect(Program::find($unusedProgram->id))->toBeNull();
    } finally {
        $this->tenantContext->forget();
    }
});
