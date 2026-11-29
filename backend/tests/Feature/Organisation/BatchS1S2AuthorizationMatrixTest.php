<?php

declare(strict_types=1);

namespace Tests\Feature\Organisation;

use App\Core\Tenancy\Services\TenantProvisioner;
use App\Core\Tenancy\TenantContext;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use App\Modules\Organisation\Actions\CreateBatchAction;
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

it('enforces the ADR-0005/0014 S1/S2 vs S3+ authorization matrix and S2->S3 coordinator handoff', function () {
    config(['app_profile.deploy_profile' => 'cloud']);

    $tenant = $this->provisioner->provision('tenant_s1s2_matrix', 'Matrix Poly', 's1s2matrix.test', 'cloud');
    $this->tenantContext->setTenant($tenant);

    try {
        app(KeralaPolytechnicProfileSeeder::class)->run();

        $deptCE = Department::where('code', 'CE')->firstOrFail();
        $deptGenAided = Department::where('code', 'GEN_AIDED')->firstOrFail();
        $progCE = Program::where('code', 'DCE')->firstOrFail();
        $acadYear = AcademicYear::where('label', '2026-27')->firstOrFail();
        $reg2021 = Regulation::where('code', 'REV2021')->firstOrFail();

        $makeActor = function (string $name, string $email, string $roleKey, string $scopeType, string $scopeLabel, bool $isSingleton = false): string {
            $user = User::create([
                'type' => 'staff',
                'name' => $name,
                'email' => $email,
                'password' => Hash::make('Password123!'),
                'status' => 'active',
                'must_change_password' => false,
            ]);
            $role = Role::where('key', $roleKey)->firstOrFail();
            RoleAssignment::create([
                'user_id' => $user->id,
                'role_id' => $role->id,
                'scope_type' => $scopeType,
                'scope_label' => $scopeLabel,
                'is_singleton' => $isSingleton,
                'is_active' => true,
            ]);

            return $user->createToken($roleKey.'_token')->plainTextToken;
        };

        $ceHodToken = $makeActor('CE HOD', 'ce.hod@s1s2matrix.test', 'hod', 'department', 'd_ce', true);
        $genCoordToken = $makeActor('GEN Aided Coordinator', 'gen.coord@s1s2matrix.test', 'gen_dept_coordinator', 'department', 'd_gen_aided');
        $principalToken = $makeActor('Principal', 'principal@s1s2matrix.test', 'principal', 'institution', 'i_carmel', true);
        $meHodToken = $makeActor('ME HOD', 'me.hod@s1s2matrix.test', 'hod', 'department', 'd_me', true);

        // Create a CE S2 batch (home = CE, managing = GEN_AIDED).
        /** @var CreateBatchAction $createBatch */
        $createBatch = app(CreateBatchAction::class);
        $batch = $createBatch->execute(
            $progCE->id,
            $deptCE->id,
            $acadYear->id,
            $reg2021->id,
            'CE 2026-2029',
            'regular',
            2
        );

        expect($batch->home_department_id)->toBe($deptCE->id);
        expect($batch->managing_department_id)->toBe($deptGenAided->id);

        // 0. General Dept Coordinator MUST still get 403 when trying to create a new batch under CE home department.
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$genCoordToken}"])
            ->postJson('http://s1s2matrix.test/api/v1/batches', [
                'program_id' => $progCE->id,
                'home_department_id' => $deptCE->id,
                'academic_year_id' => $acadYear->id,
                'regulation_id' => $reg2021->id,
                'name' => 'Unauthorized CE Batch',
                'entry_type' => 'regular',
                'current_semester' => 1,
            ])
            ->assertStatus(403)
            ->assertHeader('Content-Type', 'application/problem+json');

        // =====================================================================
        // PHASE 1: S2 (home = CE, managing = GEN_AIDED)
        // =====================================================================

        // 1a. CE HOD: view ONLY at S1/S2; edit, sub-batch create, preview, promote -> 403.
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$ceHodToken}"])
            ->getJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}")
            ->assertStatus(200);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$ceHodToken}"])
            ->putJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}", ['name' => 'CE HOD S2 Edit'])
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$ceHodToken}"])
            ->postJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}/sub-batches", [
                'kind' => 'mentoring',
                'name' => 'CE HOD S2 Group',
            ])
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$ceHodToken}"])
            ->getJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}/promotion-preview")
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();
        $this->withHeaders([
            'Authorization' => "Bearer {$ceHodToken}",
            'Idempotency-Key' => 'ce-hod-s2-promote',
        ])->postJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}/promote", [
            'expected_current_semester' => 2,
        ])->assertStatus(403);

        // 1b. Unrelated ME HOD: 403 on everything at S2.
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$meHodToken}"])
            ->getJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}")
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$meHodToken}"])
            ->putJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}", ['name' => 'ME HOD S2 Edit'])
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$meHodToken}"])
            ->postJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}/sub-batches", [
                'kind' => 'mentoring',
                'name' => 'ME HOD S2 Group',
            ])
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();
        $this->withHeaders([
            'Authorization' => "Bearer {$meHodToken}",
            'Idempotency-Key' => 'me-hod-s2-promote',
        ])->postJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}/promote", [
            'expected_current_semester' => 2,
        ])->assertStatus(403);

        // 1c. Principal: full access at S2 (view, edit, sub-batch create, preview).
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->getJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}")
            ->assertStatus(200);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->putJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}", ['name' => 'CE 2026-2029 Principal'])
            ->assertStatus(200);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->postJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}/sub-batches", [
                'kind' => 'workshop',
                'name' => 'Workshop Batch 1',
            ])
            ->assertStatus(201);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->getJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}/promotion-preview")
            ->assertStatus(200)
            ->assertJsonPath('data.current_semester', 2)
            ->assertJsonPath('data.governance_transfers', true);

        // 1d. GEN_AIDED Coordinator: full access at S2 (view, edit, sub-batch create, preview, promote).
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$genCoordToken}"])
            ->getJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}")
            ->assertStatus(200);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$genCoordToken}"])
            ->putJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}", ['name' => 'CE 2026-2029 GenCoord'])
            ->assertStatus(200);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$genCoordToken}"])
            ->postJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}/sub-batches", [
                'kind' => 'mentoring',
                'name' => 'Group A',
            ])
            ->assertStatus(201);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$genCoordToken}"])
            ->getJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}/promotion-preview")
            ->assertStatus(200)
            ->assertJsonPath('data.current_semester', 2)
            ->assertJsonPath('data.next_semester', 3);

        // Handoff: GEN_AIDED Coordinator promotes S2 -> S3.
        // Promote response MUST succeed (200) even though coordinator loses access immediately after.
        $this->app['auth']->forgetGuards();
        $this->withHeaders([
            'Authorization' => "Bearer {$genCoordToken}",
            'Idempotency-Key' => 'gen-coord-s2-to-s3',
        ])->postJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}/promote", [
            'expected_current_semester' => 2,
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.current_semester', 3)
            ->assertJsonPath('data.managing_department_id', $deptCE->id);

        // =====================================================================
        // PHASE 2: S3 (home = CE, managing = CE after handoff)
        // =====================================================================

        // 2a. GEN_AIDED Coordinator: immediately loses ALL access at S3 (view, edit, sub-batches, preview, promote -> 403).
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$genCoordToken}"])
            ->getJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}")
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$genCoordToken}"])
            ->putJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}", ['name' => 'GenCoord S3 Edit'])
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$genCoordToken}"])
            ->postJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}/sub-batches", [
                'kind' => 'lab',
                'name' => 'GenCoord S3 Lab',
            ])
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$genCoordToken}"])
            ->getJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}/promotion-preview")
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();
        $this->withHeaders([
            'Authorization' => "Bearer {$genCoordToken}",
            'Idempotency-Key' => 'gen-coord-s3-promote',
        ])->postJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}/promote", [
            'expected_current_semester' => 3,
        ])->assertStatus(403);

        // 2b. Unrelated ME HOD: still 403 on everything at S3.
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$meHodToken}"])
            ->getJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}")
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$meHodToken}"])
            ->putJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}", ['name' => 'ME HOD S3 Edit'])
            ->assertStatus(403);

        // 2c. Principal: retains full access at S3.
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->getJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}")
            ->assertStatus(200);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->putJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}", ['name' => 'CE 2026-2029 S3 Principal'])
            ->assertStatus(200);

        // 2d. CE HOD: now has FULL access at S3 (view, edit, sub-batch create, preview, promote).
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$ceHodToken}"])
            ->getJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}")
            ->assertStatus(200);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$ceHodToken}"])
            ->putJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}", ['name' => 'CE 2026-2029 S3 CE HOD'])
            ->assertStatus(200);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$ceHodToken}"])
            ->postJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}/sub-batches", [
                'kind' => 'lab',
                'name' => 'Survey Lab Batch 1',
            ])
            ->assertStatus(201);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$ceHodToken}"])
            ->getJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}/promotion-preview")
            ->assertStatus(200)
            ->assertJsonPath('data.current_semester', 3)
            ->assertJsonPath('data.next_semester', 4);

        $this->app['auth']->forgetGuards();
        $this->withHeaders([
            'Authorization' => "Bearer {$ceHodToken}",
            'Idempotency-Key' => 'ce-hod-s3-to-s4',
        ])->postJson("http://s1s2matrix.test/api/v1/batches/{$batch->id}/promote", [
            'expected_current_semester' => 3,
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.current_semester', 4)
            ->assertJsonPath('data.managing_department_id', $deptCE->id);
    } finally {
        $this->tenantContext->forget();
    }
});
