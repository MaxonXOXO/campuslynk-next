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
use App\Modules\Organisation\Events\GovernanceRuleUpdated;
use App\Modules\Organisation\Models\AcademicYear;
use App\Modules\Organisation\Models\Batch;
use App\Modules\Organisation\Models\Department;
use App\Modules\Organisation\Models\DepartmentSemesterGovernance;
use App\Modules\Organisation\Models\Program;
use App\Modules\Organisation\Models\Regulation;
use App\Modules\Organisation\Models\SubBatch;
use Illuminate\Support\Facades\Event;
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

it('recomputes managing_department_id and managing_path on active batch and sub-batch and dispatches GovernanceRuleUpdated when updating an S1/S2 governance rule', function () {
    config(['app_profile.deploy_profile' => 'cloud']);

    $tenant = $this->provisioner->provision('tenant_gov_rule', 'Gov Rule Poly', 'govrule.test', 'cloud');
    $this->tenantContext->setTenant($tenant);

    try {
        app(KeralaPolytechnicProfileSeeder::class)->run();

        $superAdmin = User::create([
            'type' => 'staff',
            'name' => 'Super Admin User',
            'email' => 'superadmin@govrule.test',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
            'must_change_password' => false,
        ]);

        $superAdminRole = Role::where('key', 'super_admin')->firstOrFail();
        RoleAssignment::create([
            'user_id' => $superAdmin->id,
            'role_id' => $superAdminRole->id,
            'scope_type' => 'institution',
            'scope_label' => 'i_carmel',
            'is_active' => true,
            'valid_from' => now()->subDay(),
        ]);

        $token = $superAdmin->createToken('web')->plainTextToken;

        $ceDept = Department::where('code', 'CE')->firstOrFail();
        $genDept = Department::where('code', 'GEN_AIDED')->firstOrFail();
        $ceProgram = Program::where('code', 'DCE')->firstOrFail();
        $academicYear = AcademicYear::firstOrFail();
        $regulation = Regulation::firstOrFail();

        /** @var Batch $batch */
        $batch = app(CreateBatchAction::class)->execute(
            $ceProgram->id,
            $ceDept->id,
            $academicYear->id,
            $regulation->id,
            '2026 CE Batch',
            'regular',
            1,
        );

        /** @var SubBatch $subBatch */
        $subBatch = SubBatch::create([
            'batch_id' => $batch->id,
            'kind' => 'lab',
            'name' => 'Group A',
            'scope_label' => 'group_a',
            'home_path' => $batch->home_path.'.group_a',
            'managing_path' => $batch->managing_path.'.group_a',
        ]);

        expect($batch->managing_department_id)->toBe($genDept->id);
        expect($batch->managing_path)->toContain(".{$genDept->scope_label}.");
        expect($subBatch->managing_path)->toContain(".{$genDept->scope_label}.");

        /** @var DepartmentSemesterGovernance $rule */
        $rule = DepartmentSemesterGovernance::where('home_department_id', $ceDept->id)
            ->where('semester_from', 1)
            ->where('semester_to', 2)
            ->firstOrFail();

        Event::fake([GovernanceRuleUpdated::class]);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'X-Tenant' => 'tenant_gov_rule',
        ])->putJson("http://govrule.test/api/v1/governance-rules/{$rule->id}", [
            'managing_department_id' => $ceDept->id,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.managing_department_id', $ceDept->id);

        $this->tenantContext->setTenant($tenant);
        $batch->refresh();
        $subBatch->refresh();

        expect($batch->managing_department_id)->toBe($ceDept->id);
        expect($batch->managing_path)->toContain(".{$ceDept->scope_label}.");
        expect($subBatch->managing_path)->toContain(".{$ceDept->scope_label}.");

        Event::assertDispatched(GovernanceRuleUpdated::class, function (GovernanceRuleUpdated $event) use ($rule, $ceDept): bool {
            return $event->rule->id === $rule->id
                && $event->rule->managing_department_id === $ceDept->id;
        });
    } finally {
        $this->tenantContext->forget();
    }
});

it('matches GET /governance-rules affected counts with actually updated batches and sub-batches, and re-resolves cohorts leaving a shrunk range', function () {
    config(['app_profile.deploy_profile' => 'cloud']);

    $tenant = $this->provisioner->provision('tenant_gov_parity', 'Gov Parity Poly', 'govparity.test', 'cloud');
    $this->tenantContext->setTenant($tenant);

    try {
        app(KeralaPolytechnicProfileSeeder::class)->run();

        $principal = User::create([
            'type' => 'staff',
            'name' => 'Principal Parity',
            'email' => 'principal@govparity.test',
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

        $token = $principal->createToken('web')->plainTextToken;

        $ceDept = Department::where('code', 'CE')->firstOrFail();
        $genDept = Department::where('code', 'GEN_AIDED')->firstOrFail();
        $ceProgram = Program::where('code', 'DCE')->firstOrFail();
        $academicYear = AcademicYear::firstOrFail();
        $regulation = Regulation::firstOrFail();

        /** @var CreateBatchAction $createBatch */
        $createBatch = app(CreateBatchAction::class);
        $s1Batch = $createBatch->execute($ceProgram->id, $ceDept->id, $academicYear->id, $regulation->id, 'CE 2026 S1', 'regular', 1);
        $s2Batch = $createBatch->execute($ceProgram->id, $ceDept->id, $academicYear->id, $regulation->id, 'CE 2025 S2', 'regular', 2);
        $s3Batch = $createBatch->execute($ceProgram->id, $ceDept->id, $academicYear->id, $regulation->id, 'CE 2024 S3', 'regular', 3);
        $archivedS1 = $createBatch->execute($ceProgram->id, $ceDept->id, $academicYear->id, $regulation->id, 'CE Archived S1', 'regular', 1);
        $archivedS1->status = 'archived';
        $archivedS1->save();

        $s1SubA = SubBatch::create([
            'batch_id' => $s1Batch->id,
            'kind' => 'lab',
            'name' => 'S1 Lab A',
            'scope_label' => 'sb_s1_lab_a',
            'home_path' => $s1Batch->home_path.'.sb_s1_lab_a',
            'managing_path' => $s1Batch->managing_path.'.sb_s1_lab_a',
        ]);
        $s2SubA = SubBatch::create([
            'batch_id' => $s2Batch->id,
            'kind' => 'lab',
            'name' => 'S2 Lab A',
            'scope_label' => 'sb_s2_lab_a',
            'home_path' => $s2Batch->home_path.'.sb_s2_lab_a',
            'managing_path' => $s2Batch->managing_path.'.sb_s2_lab_a',
        ]);
        $s2SubB = SubBatch::create([
            'batch_id' => $s2Batch->id,
            'kind' => 'mentoring',
            'name' => 'S2 Mentor B',
            'scope_label' => 'sb_s2_mentor_b',
            'home_path' => $s2Batch->home_path.'.sb_s2_mentor_b',
            'managing_path' => $s2Batch->managing_path.'.sb_s2_mentor_b',
        ]);
        $s3SubA = SubBatch::create([
            'batch_id' => $s3Batch->id,
            'kind' => 'lab',
            'name' => 'S3 Lab A',
            'scope_label' => 'sb_s3_lab_a',
            'home_path' => $s3Batch->home_path.'.sb_s3_lab_a',
            'managing_path' => $s3Batch->managing_path.'.sb_s3_lab_a',
        ]);

        /** @var DepartmentSemesterGovernance $rule */
        $rule = DepartmentSemesterGovernance::where('home_department_id', $ceDept->id)
            ->where('semester_from', 1)
            ->where('semester_to', 2)
            ->firstOrFail();

        // (a) Count parity when changing managing_department_id only
        $indexRes = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson('http://govparity.test/api/v1/governance-rules');
        $indexRes->assertOk();

        $ruleRow = collect($indexRes->json('data'))->firstWhere('id', $rule->id);
        expect($ruleRow)->not->toBeNull();
        $reportedBatches = (int) $ruleRow['affected_batches_count'];
        $reportedSubBatches = (int) $ruleRow['affected_sub_batches_count'];

        $this->tenantContext->setTenant($tenant);
        $beforeBatches = Batch::all()->keyBy('id')->map(fn (Batch $b) => [$b->managing_department_id, $b->managing_path]);
        $beforeSubs = SubBatch::all()->keyBy('id')->map(fn (SubBatch $sb) => $sb->managing_path);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->putJson("http://govparity.test/api/v1/governance-rules/{$rule->id}", [
                'managing_department_id' => $ceDept->id,
            ])->assertOk();

        $this->tenantContext->setTenant($tenant);
        $changedBatches = Batch::all()->filter(
            fn (Batch $b): bool => [$b->managing_department_id, $b->managing_path] !== $beforeBatches->get($b->id)
        )->count();
        $changedSubs = SubBatch::all()->filter(
            fn (SubBatch $sb): bool => $sb->managing_path !== $beforeSubs->get($sb->id)
        )->count();

        expect($changedBatches)->toBe($reportedBatches)->toBe(2)
            ->and($changedSubs)->toBe($reportedSubBatches)->toBe(3);

        // Restore managing dept to GEN_AIDED, then (b) shrink range from Sem 1-2 to Sem 1-1
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->putJson("http://govparity.test/api/v1/governance-rules/{$rule->id}", [
                'managing_department_id' => $genDept->id,
            ])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->putJson("http://govparity.test/api/v1/governance-rules/{$rule->id}", [
                'semester_from' => 1,
                'semester_to' => 1,
            ])->assertOk();

        $this->tenantContext->setTenant($tenant);
        $s1Batch->refresh();
        $s2Batch->refresh();
        $s1SubA->refresh();
        $s2SubA->refresh();
        $s2SubB->refresh();
        $s3SubA->refresh();

        expect($s1Batch->managing_department_id)->toBe($genDept->id)
            ->and($s1SubA->managing_path)->toContain(".{$genDept->scope_label}.")
            ->and($s2Batch->managing_department_id)->toBe($ceDept->id)
            ->and($s2Batch->managing_path)->toContain(".{$ceDept->scope_label}.")
            ->and($s2SubA->managing_path)->toContain(".{$ceDept->scope_label}.")
            ->and($s2SubB->managing_path)->toContain(".{$ceDept->scope_label}.")
            ->and($s3SubA->managing_path)->toContain(".{$ceDept->scope_label}.");
    } finally {
        $this->tenantContext->forget();
    }
});
