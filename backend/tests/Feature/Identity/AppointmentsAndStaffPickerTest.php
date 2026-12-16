<?php

declare(strict_types=1);

use App\Core\Tenancy\Services\TenantProvisioner;
use App\Core\Tenancy\TenantContext;
use App\Modules\Identity\Database\Seeders\RbacBaselineSeeder;
use App\Modules\Identity\Models\Activity;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use App\Modules\Organisation\Actions\CreateBatchAction;
use App\Modules\Organisation\Database\Seeders\KeralaPolytechnicProfileSeeder;
use App\Modules\Organisation\Models\AcademicYear;
use App\Modules\Organisation\Models\Department;
use App\Modules\Organisation\Models\Program;
use App\Modules\Organisation\Models\Regulation;
use Illuminate\Support\Carbon;
use Tests\Feature\Tenancy\TenancyTestHelper;

uses(TenancyTestHelper::class);

beforeEach(function () {
    $this->purgeAllTenantDatabases();
    $this->provisioner = app(TenantProvisioner::class);
    $this->tenantContext = app(TenantContext::class);

    $this->tenant = $this->provisioner->provision('tenant_appt', 'Appointments College', 'appt.test', 'cloud');
    $this->tenantContext->setTenant($this->tenant);
    app(RbacBaselineSeeder::class)->run();
    app(KeralaPolytechnicProfileSeeder::class)->run();

    $this->ceDept = Department::where('code', 'CE')->firstOrFail();
    $this->meDept = Department::where('code', 'ME')->firstOrFail();
    $this->genAided = Department::where('code', 'GEN_AIDED')->firstOrFail();

    $dceProg = Program::where('code', 'DCE')->firstOrFail();
    $reg = Regulation::firstOrFail();
    $ay = AcademicYear::firstOrFail();

    $createBatch = app(CreateBatchAction::class);
    $this->ceS1Batch = $createBatch->execute(
        programId: $dceProg->id,
        homeDepartmentId: $this->ceDept->id,
        academicYearId: $ay->id,
        regulationId: $reg->id,
        name: 'CE 2026 S1',
        entryType: 'regular',
        currentSemester: 1,
    );
    $this->ceS3Batch = $createBatch->execute(
        programId: $dceProg->id,
        homeDepartmentId: $this->ceDept->id,
        academicYearId: $ay->id,
        regulationId: $reg->id,
        name: 'CE 2025 S3',
        entryType: 'regular',
        currentSemester: 3,
    );

    $this->superAdmin = User::create([
        'type' => 'staff',
        'name' => 'Super Admin',
        'email' => 'sa@appt.test',
        'password' => 'Secret@123!',
        'must_change_password' => false,
        'status' => 'active',
    ]);
    RoleAssignment::create([
        'user_id' => $this->superAdmin->id,
        'role_id' => Role::where('key', 'super_admin')->firstOrFail()->id,
        'scope_type' => 'institution',
        'scope_label' => 'i_carmel',
        'valid_from' => Carbon::now()->subDay(),
        'is_active' => true,
    ]);

    $this->principal = User::create([
        'type' => 'staff',
        'name' => 'Principal User',
        'email' => 'principal@appt.test',
        'password' => 'Secret@123!',
        'must_change_password' => false,
        'status' => 'active',
    ]);
    RoleAssignment::create([
        'user_id' => $this->principal->id,
        'role_id' => Role::where('key', 'principal')->firstOrFail()->id,
        'scope_type' => 'institution',
        'scope_label' => 'i_carmel',
        'valid_from' => Carbon::now()->subDay(),
        'is_active' => true,
    ]);

    $this->hodCe = User::create([
        'type' => 'staff',
        'name' => 'CE HOD',
        'email' => 'hod.ce@appt.test',
        'password' => 'Secret@123!',
        'must_change_password' => false,
        'status' => 'active',
    ]);
    RoleAssignment::create([
        'user_id' => $this->hodCe->id,
        'role_id' => Role::where('key', 'hod')->firstOrFail()->id,
        'scope_type' => 'department',
        'scope_id' => $this->ceDept->id,
        'scope_label' => $this->ceDept->scope_label,
        'valid_from' => Carbon::now()->subDay(),
        'is_active' => true,
    ]);

    $this->genCoord = User::create([
        'type' => 'staff',
        'name' => 'Gen Aided Coordinator',
        'email' => 'gencoord@appt.test',
        'password' => 'Secret@123!',
        'must_change_password' => false,
        'status' => 'active',
    ]);
    RoleAssignment::create([
        'user_id' => $this->genCoord->id,
        'role_id' => Role::where('key', 'gen_dept_coordinator')->firstOrFail()->id,
        'scope_type' => 'department',
        'scope_id' => $this->genAided->id,
        'scope_label' => $this->genAided->scope_label,
        'valid_from' => Carbon::now()->subDay(),
        'is_active' => true,
    ]);

    $this->ceLecturer = User::create([
        'type' => 'staff',
        'name' => 'Alice Civil Staff',
        'email' => 'alice.ce@appt.test',
        'mobile' => '9876500001',
        'password' => 'Secret@123!',
        'must_change_password' => false,
        'status' => 'active',
    ]);
    RoleAssignment::create([
        'user_id' => $this->ceLecturer->id,
        'role_id' => Role::where('key', 'lecturer')->firstOrFail()->id,
        'scope_type' => 'department',
        'scope_id' => $this->ceDept->id,
        'scope_label' => $this->ceDept->scope_label,
        'valid_from' => Carbon::now()->subDay(),
        'is_active' => true,
    ]);

    $this->ceLecturerTwo = User::create([
        'type' => 'staff',
        'name' => 'Bob Civil Staff',
        'email' => 'bob.ce@appt.test',
        'mobile' => '9876500002',
        'password' => 'Secret@123!',
        'must_change_password' => false,
        'status' => 'active',
    ]);
    RoleAssignment::create([
        'user_id' => $this->ceLecturerTwo->id,
        'role_id' => Role::where('key', 'lecturer')->firstOrFail()->id,
        'scope_type' => 'department',
        'scope_id' => $this->ceDept->id,
        'scope_label' => $this->ceDept->scope_label,
        'valid_from' => Carbon::now()->subDay(),
        'is_active' => true,
    ]);

    $this->meLecturer = User::create([
        'type' => 'staff',
        'name' => 'Alice Mechanical Staff',
        'email' => 'alice.me@appt.test',
        'mobile' => '9876500003',
        'password' => 'Secret@123!',
        'must_change_password' => false,
        'status' => 'active',
    ]);
    RoleAssignment::create([
        'user_id' => $this->meLecturer->id,
        'role_id' => Role::where('key', 'lecturer')->firstOrFail()->id,
        'scope_type' => 'department',
        'scope_id' => $this->meDept->id,
        'scope_label' => $this->meDept->scope_label,
        'valid_from' => Carbon::now()->subDay(),
        'is_active' => true,
    ]);

    $this->genStaff = User::create([
        'type' => 'staff',
        'name' => 'Alice General Staff',
        'email' => 'alice.gen@appt.test',
        'mobile' => '9876500004',
        'password' => 'Secret@123!',
        'must_change_password' => false,
        'status' => 'active',
    ]);
    RoleAssignment::create([
        'user_id' => $this->genStaff->id,
        'role_id' => Role::where('key', 'lecturer')->firstOrFail()->id,
        'scope_type' => 'department',
        'scope_id' => $this->genAided->id,
        'scope_label' => $this->genAided->scope_label,
        'valid_from' => Carbon::now()->subDay(),
        'is_active' => true,
    ]);

    $this->student = User::create([
        'type' => 'student',
        'name' => 'Alice Student',
        'email' => 'alice.student@appt.test',
        'password' => 'Secret@123!',
        'must_change_password' => false,
        'status' => 'active',
    ]);
});

afterEach(function () {
    $this->tenantContext->forget();
    $this->purgeAllTenantDatabases();
});

describe('Appointments: Staff Pool Setting, Picker, Assignment & Replace', function () {
    it('splits settings permissions cleanly between principal and super_admin and rejects hod', function () {
        $pToken = $this->principal->createToken('p_tok')->plainTextToken;
        $saToken = $this->superAdmin->createToken('sa_tok')->plainTextToken;
        $hodToken = $this->hodCe->createToken('hod_tok')->plainTextToken;

        // HOD cannot view or update settings
        $this->withHeaders(['Authorization' => "Bearer {$hodToken}", 'X-Tenant' => 'tenant_appt'])
            ->getJson('http://appt.test/api/v1/settings')
            ->assertForbidden();
        $this->withHeaders(['Authorization' => "Bearer {$hodToken}", 'X-Tenant' => 'tenant_appt'])
            ->putJson('http://appt.test/api/v1/settings/appointments.staff_pool_scope', [
                'value' => ['scope' => 'institution'],
            ])->assertForbidden();

        // Principal sees appointments.staff_pool_scope only (default 'department') and cannot edit auth.*
        $this->app['auth']->forgetGuards();
        $pGet = $this->withHeaders(['Authorization' => "Bearer {$pToken}", 'X-Tenant' => 'tenant_appt'])
            ->getJson('http://appt.test/api/v1/settings')
            ->assertOk();
        expect($pGet->json('data.settings'))->toHaveKey('appointments.staff_pool_scope')
            ->and($pGet->json('data.settings'))->not->toHaveKey('auth.staff_self_registration_enabled')
            ->and($pGet->json('data.settings')['appointments.staff_pool_scope']['value']['scope'])->toBe('department');

        $this->withHeaders(['Authorization' => "Bearer {$pToken}", 'X-Tenant' => 'tenant_appt'])
            ->putJson('http://appt.test/api/v1/settings/auth.staff_self_registration_enabled', [
                'value' => ['enabled' => false],
            ])->assertForbidden();

        // Principal updates appointments.staff_pool_scope and setting.updated is audited via ScopedActivity
        $this->withHeaders(['Authorization' => "Bearer {$pToken}", 'X-Tenant' => 'tenant_appt'])
            ->putJson('http://appt.test/api/v1/settings/appointments.staff_pool_scope', [
                'value' => ['scope' => 'institution'],
                'reason' => 'Enable cross-department appointments',
            ])->assertOk()
            ->assertJsonPath('data.value.scope', 'institution');

        $this->tenantContext->setTenant($this->tenant);
        $audit = Activity::where('log_name', 'identity')->where('event', 'setting.updated')->latest('created_at')->first();
        expect($audit)->not->toBeNull()
            ->and($audit->properties['key'])->toBe('appointments.staff_pool_scope')
            ->and($audit->properties['new_value']['scope'])->toBe('institution');

        // Super Admin can also switch back to department
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$saToken}", 'X-Tenant' => 'tenant_appt'])
            ->putJson('http://appt.test/api/v1/settings/appointments.staff_pool_scope', [
                'value' => ['scope' => 'department'],
                'reason' => 'Restore department-only pool',
            ])->assertOk()
            ->assertJsonPath('data.value.scope', 'department');
    });

    it('enforces minimal staff picker search length, capped page size, no PII, and pool scope including gen_dept_coordinator', function () {
        $hodToken = $this->hodCe->createToken('hod_tok')->plainTextToken;
        $genToken = $this->genCoord->createToken('gen_tok')->plainTextToken;
        $pToken = $this->principal->createToken('p_tok')->plainTextToken;

        // Missing or < 2-char search rejected (422)
        $this->withHeaders(['Authorization' => "Bearer {$hodToken}", 'X-Tenant' => 'tenant_appt'])
            ->getJson('http://appt.test/api/v1/staff-picker')
            ->assertStatus(422);
        $this->withHeaders(['Authorization' => "Bearer {$hodToken}", 'X-Tenant' => 'tenant_appt'])
            ->getJson('http://appt.test/api/v1/staff-picker?search=A')
            ->assertStatus(422);

        // per_page > 25 rejected (422)
        $this->withHeaders(['Authorization' => "Bearer {$hodToken}", 'X-Tenant' => 'tenant_appt'])
            ->getJson('http://appt.test/api/v1/staff-picker?search=Alice&per_page=26')
            ->assertStatus(422);

        // Department mode: CE HOD sees Alice Civil Staff only (no ME, no Gen, no Student, no email/mobile)
        $ceRes = $this->withHeaders(['Authorization' => "Bearer {$hodToken}", 'X-Tenant' => 'tenant_appt'])
            ->getJson('http://appt.test/api/v1/staff-picker?search=Alice')
            ->assertOk();

        $ceNames = collect($ceRes->json('data'))->pluck('name')->all();
        expect($ceNames)->toBe(['Alice Civil Staff'])
            ->and($ceRes->json('meta.pool_scope'))->toBe('department')
            ->and($ceRes->json('data.0'))->not->toHaveKeys(['email', 'mobile', 'phone', 'registration_number'])
            ->and($ceRes->json('data.0.department.code'))->toBe('CE')
            ->and($ceRes->json('data.0.designations'))->toContain('Lecturer');

        // Department mode: General Dept Coordinator works via ScopeAuthorizer with zero special cases
        $this->app['auth']->forgetGuards();
        $genRes = $this->withHeaders(['Authorization' => "Bearer {$genToken}", 'X-Tenant' => 'tenant_appt'])
            ->getJson('http://appt.test/api/v1/staff-picker?search=Alice')
            ->assertOk();
        expect(collect($genRes->json('data'))->pluck('name')->all())->toBe(['Alice General Staff']);

        // Switch to institution mode via Principal
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$pToken}", 'X-Tenant' => 'tenant_appt'])
            ->putJson('http://appt.test/api/v1/settings/appointments.staff_pool_scope', [
                'value' => ['scope' => 'institution'],
                'reason' => 'Allow cross-dept picker',
            ])->assertOk();

        // Institution mode: CE HOD sees all active staff matching 'Alice' (no student)
        $this->app['auth']->forgetGuards();
        $instRes = $this->withHeaders(['Authorization' => "Bearer {$hodToken}", 'X-Tenant' => 'tenant_appt'])
            ->getJson('http://appt.test/api/v1/staff-picker?search=Alice')
            ->assertOk();
        expect(collect($instRes->json('data'))->pluck('name')->all())
            ->toContain('Alice Civil Staff', 'Alice Mechanical Staff', 'Alice General Staff')
            ->not->toContain('Alice Student')
            ->and($instRes->json('meta.pool_scope'))->toBe('institution');
    });

    it('enforces staff_pool_scope server-side in AssignRoleAction & ReplaceRoleAction and restricts hod appointment to Principal/SuperAdmin', function () {
        $hodToken = $this->hodCe->createToken('hod_tok')->plainTextToken;
        $pToken = $this->principal->createToken('p_tok')->plainTextToken;

        // HOD cannot appoint HOD (403)
        $this->withHeaders(['Authorization' => "Bearer {$hodToken}", 'X-Tenant' => 'tenant_appt'])
            ->postJson('http://appt.test/api/v1/role-assignments', [
                'user_id' => $this->ceLecturer->id,
                'role_key' => 'hod',
                'scope_type' => 'department',
                'scope_label' => $this->ceDept->scope_label,
            ])->assertForbidden();

        // Department mode: CE HOD cannot assign ME staff by direct user_id (403)
        $this->withHeaders(['Authorization' => "Bearer {$hodToken}", 'X-Tenant' => 'tenant_appt'])
            ->postJson('http://appt.test/api/v1/role-assignments', [
                'user_id' => $this->meLecturer->id,
                'role_key' => 'tutor',
                'scope_type' => 'batch',
                'scope_id' => $this->ceS3Batch->id,
                'scope_label' => $this->ceS3Batch->scope_label,
            ])->assertForbidden();

        // Department mode: CE HOD CAN assign CE staff as Tutor on S3 batch
        $this->withHeaders(['Authorization' => "Bearer {$hodToken}", 'X-Tenant' => 'tenant_appt'])
            ->postJson('http://appt.test/api/v1/role-assignments', [
                'user_id' => $this->ceLecturer->id,
                'role_key' => 'tutor',
                'scope_type' => 'batch',
                'scope_id' => $this->ceS3Batch->id,
                'scope_label' => $this->ceS3Batch->scope_label,
            ])->assertCreated();

        // Switch to institution mode
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$pToken}", 'X-Tenant' => 'tenant_appt'])
            ->putJson('http://appt.test/api/v1/settings/appointments.staff_pool_scope', [
                'value' => ['scope' => 'institution'],
                'reason' => 'Allow cross-dept tutor replacement',
            ])->assertOk();

        // Institution mode: CE HOD CAN replace CE S3 tutor with ME staff by direct ID
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$hodToken}", 'X-Tenant' => 'tenant_appt'])
            ->postJson('http://appt.test/api/v1/role-assignments/replace', [
                'user_id' => $this->meLecturer->id,
                'role_key' => 'tutor',
                'scope_type' => 'batch',
                'scope_id' => $this->ceS3Batch->id,
                'scope_label' => $this->ceS3Batch->scope_label,
                'reason' => 'Cross-department coverage for S3',
            ])->assertOk()
            ->assertJsonPath('data.user_id', $this->meLecturer->id);
    });

    it('handles singleton 409 conflicts, atomic replace with reason and ScopedActivity tags, and end-dating', function () {
        $hodToken = $this->hodCe->createToken('hod_tok')->plainTextToken;

        // 1. Assign first tutor
        $first = $this->withHeaders(['Authorization' => "Bearer {$hodToken}", 'X-Tenant' => 'tenant_appt'])
            ->postJson('http://appt.test/api/v1/role-assignments', [
                'user_id' => $this->ceLecturer->id,
                'role_key' => 'tutor',
                'scope_type' => 'batch',
                'scope_id' => $this->ceS3Batch->id,
                'scope_label' => $this->ceS3Batch->scope_label,
            ])->assertCreated();

        // 2. Duplicate singleton returns 409 Problem Details with stable type
        $conflict = $this->withHeaders(['Authorization' => "Bearer {$hodToken}", 'X-Tenant' => 'tenant_appt'])
            ->postJson('http://appt.test/api/v1/role-assignments', [
                'user_id' => $this->ceLecturerTwo->id,
                'role_key' => 'tutor',
                'scope_type' => 'batch',
                'scope_id' => $this->ceS3Batch->id,
                'scope_label' => $this->ceS3Batch->scope_label,
            ])->assertStatus(409);
        expect($conflict->json('type'))->toContain('/singleton-role-conflict');

        // 3. Replace requires reason (422 if missing)
        $this->withHeaders(['Authorization' => "Bearer {$hodToken}", 'X-Tenant' => 'tenant_appt'])
            ->postJson('http://appt.test/api/v1/role-assignments/replace', [
                'user_id' => $this->ceLecturerTwo->id,
                'role_key' => 'tutor',
                'scope_type' => 'batch',
                'scope_id' => $this->ceS3Batch->id,
                'scope_label' => $this->ceS3Batch->scope_label,
            ])->assertStatus(422);

        // 4. Atomic replace succeeds, ends old assignment, activates new, and stamps ScopedActivity tags
        $replaced = $this->withHeaders(['Authorization' => "Bearer {$hodToken}", 'X-Tenant' => 'tenant_appt'])
            ->postJson('http://appt.test/api/v1/role-assignments/replace', [
                'user_id' => $this->ceLecturerTwo->id,
                'role_key' => 'tutor',
                'scope_type' => 'batch',
                'scope_id' => $this->ceS3Batch->id,
                'scope_label' => $this->ceS3Batch->scope_label,
                'reason' => 'Semester handover to Bob',
            ])->assertOk();

        $oldId = $first->json('data.id');
        $newId = $replaced->json('data.id');
        expect($replaced->json('meta.previous_assignment_id'))->toBe($oldId);

        $this->tenantContext->setTenant($this->tenant);
        $oldRow = RoleAssignment::findOrFail($oldId);
        $newRow = RoleAssignment::findOrFail($newId);
        expect($oldRow->is_active)->toBeFalse()
            ->and($oldRow->valid_to)->not->toBeNull()
            ->and($oldRow->reason)->toBe('Semester handover to Bob')
            ->and($newRow->is_active)->toBeTrue();

        $audit = Activity::where('log_name', 'rbac')->where('event', 'role_assignment.replaced')->latest('created_at')->first();
        expect($audit)->not->toBeNull()
            ->and($audit->department_scope_label)->toBe($this->ceDept->scope_label)
            ->and($audit->batch_scope_label)->toBe($this->ceS3Batch->scope_label)
            ->and($audit->subject_user_id)->toBe($this->ceLecturerTwo->id);

        // 5. End-dating via DELETE preserves history
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$hodToken}", 'X-Tenant' => 'tenant_appt'])
            ->deleteJson("http://appt.test/api/v1/role-assignments/{$newId}", [
                'reason' => 'Term ended',
            ])->assertOk();

        $history = $this->withHeaders(['Authorization' => "Bearer {$hodToken}", 'X-Tenant' => 'tenant_appt'])
            ->getJson("http://appt.test/api/v1/role-assignments?scope_label={$this->ceS3Batch->scope_label}&active_only=false")
            ->assertOk();
        expect(count($history->json('data')))->toBe(2);
    });

    it('blocks read-only impersonation sessions on appointment settings and role-assignment mutations', function () {
        $saToken = $this->superAdmin->createToken('sa_tok')->plainTextToken;

        $impRes = $this->withHeaders(['Authorization' => "Bearer {$saToken}", 'X-Tenant' => 'tenant_appt'])
            ->postJson('http://appt.test/api/v1/impersonation', [
                'user_id' => $this->principal->id,
                'ticket' => 'SUP-202',
                'reason' => 'Investigating appointment settings view',
                'duration_minutes' => 15,
            ])->assertCreated();

        $impToken = $impRes->json('data.token');
        $this->app['auth']->forgetGuards();

        // Safe GET works
        $this->withHeaders(['Authorization' => "Bearer {$impToken}", 'X-Tenant' => 'tenant_appt'])
            ->getJson('http://appt.test/api/v1/staff-picker?search=Alice')
            ->assertOk();

        // Mutating settings, assign, and replace are blocked with 403
        $this->withHeaders(['Authorization' => "Bearer {$impToken}", 'X-Tenant' => 'tenant_appt'])
            ->putJson('http://appt.test/api/v1/settings/appointments.staff_pool_scope', [
                'value' => ['scope' => 'institution'],
            ])->assertForbidden();

        $this->withHeaders(['Authorization' => "Bearer {$impToken}", 'X-Tenant' => 'tenant_appt'])
            ->postJson('http://appt.test/api/v1/role-assignments', [
                'user_id' => $this->ceLecturer->id,
                'role_key' => 'tutor',
                'scope_type' => 'batch',
                'scope_id' => $this->ceS3Batch->id,
                'scope_label' => $this->ceS3Batch->scope_label,
            ])->assertForbidden();

        $this->withHeaders(['Authorization' => "Bearer {$impToken}", 'X-Tenant' => 'tenant_appt'])
            ->postJson('http://appt.test/api/v1/role-assignments/replace', [
                'user_id' => $this->ceLecturer->id,
                'role_key' => 'tutor',
                'scope_type' => 'batch',
                'scope_id' => $this->ceS3Batch->id,
                'scope_label' => $this->ceS3Batch->scope_label,
                'reason' => 'Blocked while impersonating',
            ])->assertForbidden();
    });
});
