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
use App\Modules\Organisation\Actions\CreateRegulationAction;
use App\Modules\Organisation\Actions\CreateSubBatchAction;
use App\Modules\Organisation\Models\AcademicYear;
use App\Modules\Organisation\Models\Batch;
use App\Modules\Organisation\Models\Department;
use App\Modules\Organisation\Models\Stream;
use App\Modules\Organisation\Models\SubBatch;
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

it('creates and deletes governance rules with impact preview parity, 409 overlap handling, cross-dept 403, and coordinator access loss', function () {
    config(['app_profile.deploy_profile' => 'cloud']);

    $tenant = $this->provisioner->provision('tenant_gov_crud', 'Gov CRUD Poly', 'govcrud.test', 'cloud');
    $this->tenantContext->setTenant($tenant);

    try {
        app(ModuleRegistry::class)->seed('baseline');

        $stream = Stream::create(['code' => 'AIDED', 'name' => 'Aided', 'scope_label' => 's_aided']);
        $deptCE = Department::create([
            'code' => 'CE',
            'name' => 'Civil Engineering',
            'stream_id' => $stream->id,
            'funding_stream' => 'AIDED',
            'kind' => 'academic',
            'scope_label' => 'd_ce',
        ]);
        $deptME = Department::create([
            'code' => 'ME',
            'name' => 'Mechanical Engineering',
            'stream_id' => $stream->id,
            'funding_stream' => 'AIDED',
            'kind' => 'academic',
            'scope_label' => 'd_me',
        ]);
        $deptGen = Department::create([
            'code' => 'GEN_AIDED',
            'name' => 'General Department (Aided)',
            'stream_id' => $stream->id,
            'funding_stream' => 'AIDED',
            'kind' => 'general',
            'scope_label' => 'd_gen_aided',
        ]);

        $makeUser = function (string $name, string $email, string $roleKey, string $scopeType, string $scopeLabel, bool $singleton = false): string {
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
                'is_singleton' => $singleton,
                'is_active' => true,
            ]);

            return $user->createToken($roleKey.'_token')->plainTextToken;
        };

        $principalToken = $makeUser('Principal', 'principal@govcrud.test', 'principal', 'institution', 'i_tenant_gov_crud', true);
        $meHodToken = $makeUser('ME HOD', 'mehod@govcrud.test', 'hod', 'department', 'd_me', true);
        $genCoordToken = $makeUser('Gen Coord', 'gencoord@govcrud.test', 'gen_dept_coordinator', 'department', 'd_gen_aided');

        $progCE = app(CreateProgramAction::class)->execute($deptCE->id, 'DCE', 'Diploma in Civil Engineering', 6);
        $year = AcademicYear::create([
            'label' => '2026-27',
            'start_date' => '2026-06-01',
            'end_date' => '2027-05-31',
            'is_current' => true,
        ]);
        $reg = app(CreateRegulationAction::class)->execute('REV2026', 'Revision 2026', 2026);

        /** @var CreateBatchAction $createBatch */
        $createBatch = app(CreateBatchAction::class);
        $s1Batch = $createBatch->execute($progCE->id, $deptCE->id, $year->id, $reg->id, 'CE S1', 'regular', 1);
        $s2Batch = $createBatch->execute($progCE->id, $deptCE->id, $year->id, $reg->id, 'CE S2', 'regular', 2);
        $s3Batch = $createBatch->execute($progCE->id, $deptCE->id, $year->id, $reg->id, 'CE S3', 'regular', 3);

        /** @var CreateSubBatchAction $createSub */
        $createSub = app(CreateSubBatchAction::class);
        $createSub->execute($s1Batch, 'lab', 'S1 Lab A');
        $createSub->execute($s2Batch, 'mentoring', 'S2 Group A');
        $createSub->execute($s3Batch, 'lab', 'S3 Lab A');

        // 1. Cross-department 403: ME HOD cannot preview or create a rule for CE
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$meHodToken}"])
            ->getJson("http://govcrud.test/api/v1/governance-rules/impact-preview?home_department_id={$deptCE->id}&managing_department_id={$deptGen->id}&semester_from=1&semester_to=2")
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$meHodToken}"])
            ->postJson('http://govcrud.test/api/v1/governance-rules', [
                'home_department_id' => $deptCE->id,
                'managing_department_id' => $deptGen->id,
                'semester_from' => 1,
                'semester_to' => 2,
            ])
            ->assertStatus(403);

        // 2. Impact preview for create (CE S1-S2 -> GEN_AIDED): 2 batches, 2 sub-batches
        $this->app['auth']->forgetGuards();
        $previewCreate = $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->getJson("http://govcrud.test/api/v1/governance-rules/impact-preview?home_department_id={$deptCE->id}&managing_department_id={$deptGen->id}&semester_from=1&semester_to=2")
            ->assertOk();

        expect($previewCreate->json('data.affected_batches_count'))->toBe(2)
            ->and($previewCreate->json('data.affected_sub_batches_count'))->toBe(2);

        $this->tenantContext->setTenant($tenant);
        $beforeCreateBatches = Batch::all()->keyBy('id')->map(fn (Batch $b) => [$b->managing_department_id, $b->managing_path]);
        $beforeCreateSubs = SubBatch::all()->keyBy('id')->map(fn (SubBatch $sb) => $sb->managing_path);

        // 3. Create rule -> 201 and actual rows changed equals preview count
        $this->app['auth']->forgetGuards();
        $createRes = $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->postJson('http://govcrud.test/api/v1/governance-rules', [
                'home_department_id' => $deptCE->id,
                'managing_department_id' => $deptGen->id,
                'semester_from' => 1,
                'semester_to' => 2,
            ])
            ->assertStatus(201);

        $ruleId = (string) $createRes->json('data.id');

        $this->tenantContext->setTenant($tenant);
        $changedCreateBatches = Batch::all()->filter(
            fn (Batch $b): bool => [$b->managing_department_id, $b->managing_path] !== $beforeCreateBatches->get($b->id)
        )->count();
        $changedCreateSubs = SubBatch::all()->filter(
            fn (SubBatch $sb): bool => $sb->managing_path !== $beforeCreateSubs->get($sb->id)
        )->count();

        expect($changedCreateBatches)->toBe(2)
            ->and($changedCreateSubs)->toBe(2);

        // Coordinator now has access to S1 batch
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$genCoordToken}"])
            ->getJson("http://govcrud.test/api/v1/batches/{$s1Batch->id}")
            ->assertOk();

        // 4. Overlap -> 409 Problem Details (and no broken transaction)
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->postJson('http://govcrud.test/api/v1/governance-rules', [
                'home_department_id' => $deptCE->id,
                'managing_department_id' => $deptGen->id,
                'semester_from' => 2,
                'semester_to' => 3,
            ])
            ->assertStatus(409)
            ->assertHeader('Content-Type', 'application/problem+json');

        // 5. Cross-department 403 on delete
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$meHodToken}"])
            ->deleteJson("http://govcrud.test/api/v1/governance-rules/{$ruleId}")
            ->assertStatus(403);

        // 6. Impact preview for delete -> 2 batches falling back to home department
        $this->app['auth']->forgetGuards();
        $previewDelete = $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->getJson("http://govcrud.test/api/v1/governance-rules/impact-preview?rule_id={$ruleId}")
            ->assertOk();

        expect($previewDelete->json('data.affected_batches_count'))->toBe(2)
            ->and($previewDelete->json('data.affected_sub_batches_count'))->toBe(2)
            ->and($previewDelete->json('data.fallback_to_home_count'))->toBe(2);

        $this->tenantContext->setTenant($tenant);
        $beforeDeleteBatches = Batch::all()->keyBy('id')->map(fn (Batch $b) => [$b->managing_department_id, $b->managing_path]);
        $beforeDeleteSubs = SubBatch::all()->keyBy('id')->map(fn (SubBatch $sb) => $sb->managing_path);

        // 7. Delete rule -> 200, S1 & S2 fall back to CE, coordinator loses access immediately
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->deleteJson("http://govcrud.test/api/v1/governance-rules/{$ruleId}")
            ->assertOk();

        $this->tenantContext->setTenant($tenant);
        $changedDeleteBatches = Batch::all()->filter(
            fn (Batch $b): bool => [$b->managing_department_id, $b->managing_path] !== $beforeDeleteBatches->get($b->id)
        )->count();
        $changedDeleteSubs = SubBatch::all()->filter(
            fn (SubBatch $sb): bool => $sb->managing_path !== $beforeDeleteSubs->get($sb->id)
        )->count();

        expect($changedDeleteBatches)->toBe(2)
            ->and($changedDeleteSubs)->toBe(2)
            ->and($s1Batch->fresh()?->managing_department_id)->toBe($deptCE->id)
            ->and($s2Batch->fresh()?->managing_department_id)->toBe($deptCE->id);

        // Coordinator immediately loses access to S1 batch after rule deletion
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$genCoordToken}"])
            ->getJson("http://govcrud.test/api/v1/batches/{$s1Batch->id}")
            ->assertStatus(403);
    } finally {
        $this->tenantContext->forget();
    }
});

