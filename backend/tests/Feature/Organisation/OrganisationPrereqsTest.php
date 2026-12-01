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
use App\Modules\Organisation\Models\Batch;
use App\Modules\Organisation\Models\Department;
use App\Modules\Organisation\Models\DepartmentSemesterGovernance;
use App\Modules\Organisation\Models\Program;
use App\Modules\Organisation\Models\Regulation;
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

it('grants Principal institution-wide Organisation management permissions and enforces object-level scope on cross-department ID guessing', function () {
    config(['app_profile.deploy_profile' => 'cloud']);

    $tenant = $this->provisioner->provision('tenant_org_prereq_scope', 'Org Prereq Poly', 'orgscope.test', 'cloud');
    $this->tenantContext->setTenant($tenant);

    try {
        app(KeralaPolytechnicProfileSeeder::class)->run();

        $principal = User::create([
            'type' => 'staff',
            'name' => 'Principal User',
            'email' => 'principal@orgscope.test',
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

        $ceHod = User::create([
            'type' => 'staff',
            'name' => 'CE HOD User',
            'email' => 'cehod@orgscope.test',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
            'must_change_password' => false,
        ]);
        $hodRole = Role::where('key', 'hod')->firstOrFail();
        RoleAssignment::create([
            'user_id' => $ceHod->id,
            'role_id' => $hodRole->id,
            'scope_type' => 'department',
            'scope_label' => 'd_ce',
            'is_singleton' => true,
            'is_active' => true,
        ]);

        $deptCE = Department::where('code', 'CE')->firstOrFail();
        $deptME = Department::where('code', 'ME')->firstOrFail();
        $progCE = Program::where('code', 'DCE')->firstOrFail();
        $progME = Program::where('code', 'DME')->firstOrFail();
        $acadYear = AcademicYear::where('label', '2026-27')->firstOrFail();
        $reg2021 = Regulation::where('code', 'REV2021')->firstOrFail();

        /** @var CreateBatchAction $createBatch */
        $createBatch = app(CreateBatchAction::class);
        $ceBatchS3 = $createBatch->execute($progCE->id, $deptCE->id, $acadYear->id, $reg2021->id, 'CE 2026 S3', 'regular', 3);
        $meBatchS3 = $createBatch->execute($progME->id, $deptME->id, $acadYear->id, $reg2021->id, 'ME 2026 S3', 'regular', 3);

        $meSubBatch = SubBatch::create([
            'batch_id' => $meBatchS3->id,
            'kind' => 'lab',
            'name' => 'ME Lab A',
            'scope_label' => 'me_lab_a',
            'home_path' => $meBatchS3->home_path.'.me_lab_a',
            'managing_path' => $meBatchS3->managing_path.'.me_lab_a',
        ]);

        $ceRule = DepartmentSemesterGovernance::where('home_department_id', $deptCE->id)
            ->where('semester_from', 1)
            ->firstOrFail();
        $meRule = DepartmentSemesterGovernance::where('home_department_id', $deptME->id)
            ->where('semester_from', 1)
            ->firstOrFail();

        $principalToken = $principal->createToken('principal')->plainTextToken;
        $ceHodToken = $ceHod->createToken('ce_hod')->plainTextToken;

        // 1. Principal can create & update Program, Batch, SubBatch, Promote Batch, and Governance Rule
        $createdProg = $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->postJson('http://orgscope.test/api/v1/programs', [
                'department_id' => $deptME->id,
                'code' => 'DME2',
                'name' => 'Diploma in Mechanical Robotics',
                'duration_semesters' => 6,
            ]);
        $createdProg->assertStatus(201);
        $createdProgId = (string) $createdProg->json('data.id');

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->putJson("http://orgscope.test/api/v1/programs/{$createdProgId}", [
                'name' => 'Diploma in Robotics',
                'duration_semesters' => 6,
            ])->assertStatus(200);

        $this->app['auth']->forgetGuards();
        $createdBatch = $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->postJson('http://orgscope.test/api/v1/batches', [
                'program_id' => $progME->id,
                'home_department_id' => $deptME->id,
                'academic_year_id' => $acadYear->id,
                'regulation_id' => $reg2021->id,
                'name' => 'ME Principal Batch S1',
                'current_semester' => 1,
            ]);
        $createdBatch->assertStatus(201);
        $createdBatchId = (string) $createdBatch->json('data.id');

        $this->app['auth']->forgetGuards();
        $createdSub = $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->postJson("http://orgscope.test/api/v1/batches/{$createdBatchId}/sub-batches", [
                'kind' => 'mentoring',
                'name' => 'Mentor Group 1',
            ]);
        $createdSub->assertStatus(201);
        $createdSubId = (string) $createdSub->json('data.id');

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->postJson("http://orgscope.test/api/v1/batches/{$createdBatchId}/sub-batches", [
                'kind' => 'lab',
                'name' => 'Too Long Offering',
                'course_offering_id' => str_repeat('A', 27),
            ])->assertStatus(422);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->putJson("http://orgscope.test/api/v1/sub-batches/{$createdSubId}", [
                'course_offering_id' => str_repeat('B', 27),
            ])->assertStatus(422);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->putJson("http://orgscope.test/api/v1/sub-batches/{$createdSubId}", [
                'name' => 'Mentor Group A',
            ])->assertStatus(200);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->postJson("http://orgscope.test/api/v1/batches/{$createdBatchId}/promote", [
                'expected_current_semester' => 1,
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.current_semester', 2);

        $this->app['auth']->forgetGuards();
        $govIndex = $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->getJson('http://orgscope.test/api/v1/governance-rules');
        $govIndex->assertStatus(200);
        $meS1RuleRow = collect($govIndex->json('data'))->firstWhere('id', $meRule->id);
        expect($meS1RuleRow)->not->toBeNull()
            ->and($meS1RuleRow['affected_batches_count'])->toBe(1)
            ->and($meS1RuleRow['affected_sub_batches_count'])->toBe(1);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->putJson("http://orgscope.test/api/v1/governance-rules/{$meRule->id}", [
                'managing_department_id' => $deptME->id,
            ])->assertStatus(200);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$principalToken}"])
            ->deleteJson("http://orgscope.test/api/v1/sub-batches/{$createdSubId}")
            ->assertStatus(200);

        // 2. CE HOD cannot read/write ME objects by guessing their ULIDs
        $this->app['auth']->forgetGuards();
        $ceProgList = $this->withHeaders(['Authorization' => "Bearer {$ceHodToken}"])
            ->getJson('http://orgscope.test/api/v1/programs');
        $ceProgList->assertStatus(200);
        $progIds = collect($ceProgList->json('data'))->pluck('id')->all();
        expect($progIds)->toContain($progCE->id)
            ->and($progIds)->not->toContain($progME->id);

        $this->app['auth']->forgetGuards();
        $ceGovList = $this->withHeaders(['Authorization' => "Bearer {$ceHodToken}"])
            ->getJson('http://orgscope.test/api/v1/governance-rules');
        $ceGovList->assertStatus(200);
        $govIds = collect($ceGovList->json('data'))->pluck('id')->all();
        expect($govIds)->toContain($ceRule->id)
            ->and($govIds)->not->toContain($meRule->id);

        $forbiddenCalls = [
            ['GET', "http://orgscope.test/api/v1/programs/{$progME->id}", []],
            ['POST', 'http://orgscope.test/api/v1/programs', ['department_id' => $deptME->id, 'code' => 'ROGUE', 'name' => 'Rogue']],
            ['PUT', "http://orgscope.test/api/v1/programs/{$progME->id}", ['name' => 'Hijacked ME']],
            ['POST', 'http://orgscope.test/api/v1/batches', [
                'program_id' => $progME->id,
                'home_department_id' => $deptME->id,
                'academic_year_id' => $acadYear->id,
                'regulation_id' => $reg2021->id,
                'name' => 'Rogue ME Batch',
                'current_semester' => 3,
            ]],
            ['PUT', "http://orgscope.test/api/v1/batches/{$meBatchS3->id}", ['name' => 'Hijacked Batch']],
            ['GET', "http://orgscope.test/api/v1/batches/{$meBatchS3->id}/promotion-preview", []],
            ['POST', "http://orgscope.test/api/v1/batches/{$meBatchS3->id}/promote", []],
            ['PUT', "http://orgscope.test/api/v1/sub-batches/{$meSubBatch->id}", ['name' => 'Hijacked Sub']],
            ['DELETE', "http://orgscope.test/api/v1/sub-batches/{$meSubBatch->id}", []],
            ['PUT', "http://orgscope.test/api/v1/governance-rules/{$meRule->id}", ['managing_department_id' => $deptCE->id]],
        ];

        foreach ($forbiddenCalls as [$method, $url, $payload]) {
            $this->app['auth']->forgetGuards();
            $res = $this->withHeaders(['Authorization' => "Bearer {$ceHodToken}"])
                ->json($method, $url, $payload);
            $res->assertStatus(403)
                ->assertHeader('Content-Type', 'application/problem+json');
        }

        // Control check: CE HOD CAN preview promotion on own S3 batch
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$ceHodToken}"])
            ->getJson("http://orgscope.test/api/v1/batches/{$ceBatchS3->id}/promotion-preview")
            ->assertStatus(200)
            ->assertJsonPath('data.next_semester', 4);
    } finally {
        $this->tenantContext->forget();
    }
});

it('matches GET /batches/{id}/promotion-preview with actual PromoteBatchSemesterAction result including S2 to S3 archival and S6 limit', function () {
    config(['app_profile.deploy_profile' => 'cloud']);

    $tenant = $this->provisioner->provision('tenant_org_prereq_prev', 'Preview Poly', 'preview.test', 'cloud');
    $this->tenantContext->setTenant($tenant);

    try {
        app(KeralaPolytechnicProfileSeeder::class)->run();

        $principal = User::create([
            'type' => 'staff',
            'name' => 'Principal Preview',
            'email' => 'principal@preview.test',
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

        $tutorUser = User::create([
            'type' => 'staff',
            'name' => 'First Year Tutor',
            'email' => 'tutor@preview.test',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
            'must_change_password' => false,
        ]);
        $mentorUser = User::create([
            'type' => 'staff',
            'name' => 'First Year Mentor',
            'email' => 'mentor@preview.test',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
            'must_change_password' => false,
        ]);
        $otherTutorUser = User::create([
            'type' => 'staff',
            'name' => 'Other Batch Tutor',
            'email' => 'othertutor@preview.test',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
            'must_change_password' => false,
        ]);

        $tutorRole = Role::where('key', 'tutor')->firstOrFail();
        $mentorRole = Role::where('key', 'mentor')->firstOrFail();

        $deptCE = Department::where('code', 'CE')->firstOrFail();
        $deptGenAided = Department::where('code', 'GEN_AIDED')->firstOrFail();
        $progCE = Program::where('code', 'DCE')->firstOrFail();
        $acadYear = AcademicYear::where('label', '2026-27')->firstOrFail();
        $reg2021 = Regulation::where('code', 'REV2021')->firstOrFail();

        /** @var CreateBatchAction $createBatch */
        $createBatch = app(CreateBatchAction::class);
        $s2Batch = $createBatch->execute($progCE->id, $deptCE->id, $acadYear->id, $reg2021->id, 'CE 2026 S2', 'regular', 2);
        $otherBatch = $createBatch->execute($progCE->id, $deptCE->id, $acadYear->id, $reg2021->id, 'CE 2025 Other', 'regular', 2);
        $s6Batch = $createBatch->execute($progCE->id, $deptCE->id, $acadYear->id, $reg2021->id, 'CE 2024 S6', 'regular', 6);

        SubBatch::create([
            'batch_id' => $s2Batch->id,
            'kind' => 'lab',
            'name' => 'Lab A',
            'scope_label' => 'lab_a',
            'home_path' => $s2Batch->home_path.'.lab_a',
            'managing_path' => $s2Batch->managing_path.'.lab_a',
        ]);
        SubBatch::create([
            'batch_id' => $s2Batch->id,
            'kind' => 'mentoring',
            'name' => 'Mentor A',
            'scope_label' => 'mentor_a',
            'home_path' => $s2Batch->home_path.'.mentor_a',
            'managing_path' => $s2Batch->managing_path.'.mentor_a',
        ]);

        $tutorAssignment = RoleAssignment::create([
            'user_id' => $tutorUser->id,
            'role_id' => $tutorRole->id,
            'scope_type' => 'batch',
            'scope_label' => $s2Batch->scope_label,
            'is_singleton' => false,
            'is_active' => true,
        ]);
        $mentorAssignment = RoleAssignment::create([
            'user_id' => $mentorUser->id,
            'role_id' => $mentorRole->id,
            'scope_type' => 'batch',
            'scope_label' => $s2Batch->scope_label,
            'is_singleton' => false,
            'is_active' => true,
        ]);
        $otherAssignment = RoleAssignment::create([
            'user_id' => $otherTutorUser->id,
            'role_id' => $tutorRole->id,
            'scope_type' => 'batch',
            'scope_label' => $otherBatch->scope_label,
            'is_singleton' => false,
            'is_active' => true,
        ]);

        $token = $principal->createToken('principal_prev')->plainTextToken;

        // 1. Preview S2 -> S3 transition
        $previewRes = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson("http://preview.test/api/v1/batches/{$s2Batch->id}/promotion-preview");

        $previewRes->assertStatus(200)
            ->assertJsonPath('data.current_semester', 2)
            ->assertJsonPath('data.next_semester', 3)
            ->assertJsonPath('data.can_promote', true)
            ->assertJsonPath('data.governance_transfers', true)
            ->assertJsonPath('data.current_managing_department.id', $deptGenAided->id)
            ->assertJsonPath('data.current_managing_department.code', 'GEN_AIDED')
            ->assertJsonPath('data.projected_managing_department.id', $deptCE->id)
            ->assertJsonPath('data.projected_managing_department.code', 'CE')
            ->assertJsonPath('data.sub_batches_count', 2);

        $previewAssignments = collect($previewRes->json('data.assignments_to_archive'));
        expect($previewAssignments)->toHaveCount(2)
            ->and($previewAssignments->pluck('id')->sort()->values()->all())
            ->toBe(collect([$tutorAssignment->id, $mentorAssignment->id])->sort()->values()->all());

        $projectedManagingDeptId = (string) $previewRes->json('data.projected_managing_department.id');
        $projectedManagingPath = (string) $previewRes->json('data.projected_managing_department.managing_path');

        // 2. Execute promotion and verify actual state equals preview
        $this->app['auth']->forgetGuards();
        $promoteRes = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("http://preview.test/api/v1/batches/{$s2Batch->id}/promote", [
                'expected_current_semester' => 2,
            ]);

        $promoteRes->assertStatus(200)
            ->assertJsonPath('data.current_semester', 3)
            ->assertJsonPath('data.managing_department_id', $projectedManagingDeptId)
            ->assertJsonPath('data.managing_path', $projectedManagingPath);

        $this->tenantContext->setTenant($tenant);
        $tutorAssignment->refresh();
        $mentorAssignment->refresh();
        $otherAssignment->refresh();

        expect($tutorAssignment->is_active)->toBeFalse()
            ->and($tutorAssignment->valid_to)->not->toBeNull()
            ->and($mentorAssignment->is_active)->toBeFalse()
            ->and($mentorAssignment->valid_to)->not->toBeNull()
            ->and($otherAssignment->is_active)->toBeTrue();

        // 3. S6 batch returns can_promote = false
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson("http://preview.test/api/v1/batches/{$s6Batch->id}/promotion-preview")
            ->assertStatus(200)
            ->assertJsonPath('data.can_promote', false)
            ->assertJsonPath('data.next_semester', null)
            ->assertJsonPath('data.projected_managing_department', null)
            ->assertJsonCount(0, 'data.assignments_to_archive');
    } finally {
        $this->tenantContext->forget();
    }
});
