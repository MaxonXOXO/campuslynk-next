<?php

declare(strict_types=1);

use App\Core\Http\ProblemDetails;
use App\Core\Tenancy\Models\License;
use App\Core\Tenancy\Services\TenantProvisioner;
use App\Core\Tenancy\TenantContext;
use App\Modules\Identity\Database\Seeders\RbacBaselineSeeder;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use App\Modules\Organisation\Actions\CreateBatchAction;
use App\Modules\Organisation\Database\Seeders\KeralaPolytechnicProfileSeeder;
use App\Modules\Organisation\Models\AcademicYear;
use App\Modules\Organisation\Models\Department;
use App\Modules\Organisation\Models\Program;
use App\Modules\Organisation\Models\Regulation;
use App\Modules\Students\Models\Student;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Tenancy\TenancyTestHelper;

uses(TenancyTestHelper::class);

beforeEach(function () {
    $this->purgeAllTenantDatabases();
    $this->provisioner = app(TenantProvisioner::class);
    $this->tenantContext = app(TenantContext::class);

    $this->tenant = $this->provisioner->provision('tenant_e2e_ops', 'Operations College', 'e2eops.test', 'cloud');
    $this->tenantContext->setTenant($this->tenant);

    License::where('tenant_id', $this->tenant->id)->update([
        'modules' => ['academics', 'attendance', 'mentoring', 'communication', 'leave', 'assessment', 'office'],
    ]);

    app(RbacBaselineSeeder::class)->run();
    app(KeralaPolytechnicProfileSeeder::class)->run();
    Artisan::call('permissions:sync');

    $this->principal = User::create([
        'type' => 'staff',
        'name' => 'Principal User',
        'email' => 'principal@e2eops.test',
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

    $this->lecturer = User::create([
        'type' => 'staff',
        'name' => 'Lecturer User',
        'email' => 'lecturer@e2eops.test',
        'password' => 'Secret@123!',
        'must_change_password' => false,
        'status' => 'active',
    ]);
    RoleAssignment::create([
        'user_id' => $this->lecturer->id,
        'role_id' => Role::where('key', 'tutor')->firstOrFail()->id,
        'scope_type' => 'department',
        'scope_label' => 'd_ce',
        'valid_from' => Carbon::now()->subDay(),
        'is_active' => true,
    ]);

    $this->studentUser = User::create([
        'type' => 'student',
        'name' => 'Student User',
        'email' => 'student@e2eops.test',
        'password' => 'Secret@123!',
        'must_change_password' => false,
        'status' => 'active',
    ]);
    RoleAssignment::create([
        'user_id' => $this->studentUser->id,
        'role_id' => Role::where('key', 'student')->firstOrFail()->id,
        'scope_type' => 'institution',
        'scope_label' => 'i_carmel',
        'valid_from' => Carbon::now()->subDay(),
        'is_active' => true,
    ]);

    $program = Program::firstOrFail();
    $dept = Department::findOrFail($program->department_id);
    $regulation = Regulation::firstOrFail();
    $academicYear = AcademicYear::firstOrFail();
    $batch = app(CreateBatchAction::class)->execute(
        programId: $program->id,
        homeDepartmentId: $dept->id,
        academicYearId: $academicYear->id,
        regulationId: $regulation->id,
        name: 'OPS 2026-2029 S1',
    );
    $this->batchId = $batch->id;

    $this->studentRecord = Student::create([
        'user_id' => $this->studentUser->id,
        'home_department_id' => $dept->id,
        'admission_number' => 'ADM2026-001',
        'registration_number' => 'REG2026-001',
        'admission_year' => 2026,
        'admission_type' => 'regular',
    ]);
});

afterEach(function () {
    $this->tenantContext->forget();
    $this->purgeAllTenantDatabases();
});

it('tests mentoring, communication, leave and office modules end-to-end with license enforcement', function () {
    // 1. Mentoring
    $diaryRes = $this->actingAs($this->lecturer, 'sanctum')->postJson('http://e2eops.test/api/v1/mentoring/diaries', [
        'student_id' => $this->studentRecord->id,
        'semester' => 1,
        'meeting_date' => now()->toDateString(),
        'meeting_mode' => 'in_person',
        'discussion_category' => 'Academic Progress',
        'summary_notes' => 'Doing well in exams.',
    ]);
    $diaryRes->assertStatus(201);
    $diaryId = $diaryRes->json('id');

    $this->actingAs($this->lecturer, 'sanctum')
        ->getJson('http://e2eops.test/api/v1/mentoring/diaries')
        ->assertStatus(200);

    $this->actingAs($this->lecturer, 'sanctum')
        ->patchJson("http://e2eops.test/api/v1/mentoring/diaries/{$diaryId}/approval", [
            'approval_status' => 'approved',
        ])
        ->assertStatus(200);

    $interventionRes = $this->actingAs($this->lecturer, 'sanctum')->postJson('http://e2eops.test/api/v1/mentoring/interventions', [
        'student_id' => $this->studentRecord->id,
        'semester' => 1,
        'risk_category' => 'Attendance Low',
        'severity' => 'medium',
        'description' => 'Low attendance flagged.',
    ]);
    $interventionRes->assertStatus(201);

    $this->actingAs($this->lecturer, 'sanctum')
        ->getJson('http://e2eops.test/api/v1/mentoring/interventions')
        ->assertStatus(200);

    // 2. Communication
    $noticeRes = $this->actingAs($this->principal, 'sanctum')->postJson('http://e2eops.test/api/v1/communication/notices', [
        'title' => 'Semester Opening Notice',
        'body' => 'Classes start next week.',
        'category' => 'general',
        'audience' => 'all',
    ]);
    $noticeRes->assertStatus(201);
    $noticeId = $noticeRes->json('id');

    $this->actingAs($this->principal, 'sanctum')
        ->getJson('http://e2eops.test/api/v1/communication/notices')
        ->assertStatus(200);

    $this->actingAs($this->principal, 'sanctum')
        ->patchJson("http://e2eops.test/api/v1/communication/notices/{$noticeId}", [
            'title' => 'Updated Semester Opening Notice',
        ])
        ->assertStatus(200);

    $this->actingAs($this->principal, 'sanctum')
        ->deleteJson("http://e2eops.test/api/v1/communication/notices/{$noticeId}")
        ->assertStatus(200);

    // 3. Leave
    $studentLeaveRes = $this->actingAs($this->studentUser, 'sanctum')->postJson('http://e2eops.test/api/v1/leave/student', [
        'student_id' => $this->studentRecord->id,
        'batch_id' => $this->batchId,
        'from_date' => now()->toDateString(),
        'to_date' => now()->addDay()->toDateString(),
        'reason' => 'Fever and medical rest',
    ]);
    $studentLeaveRes->assertStatus(201);
    $studentLeaveId = $studentLeaveRes->json('data.id');

    $this->actingAs($this->principal, 'sanctum')
        ->patchJson("http://e2eops.test/api/v1/leave/student/{$studentLeaveId}/review", [
            'status' => 'approved',
            'reviewer_remarks' => 'Approved by principal',
        ])
        ->assertStatus(200);

    $deptId = $this->studentRecord->home_department_id;
    $staffLeaveRes = $this->actingAs($this->lecturer, 'sanctum')->postJson('http://e2eops.test/api/v1/leave/staff', [
        'department_id' => $deptId,
        'leave_type' => 'cl',
        'from_date' => now()->toDateString(),
        'to_date' => now()->toDateString(),
        'total_days' => 1.0,
        'reason' => 'Personal work',
    ]);
    $staffLeaveRes->assertStatus(201);
    $staffLeaveId = $staffLeaveRes->json('data.id');

    $this->actingAs($this->principal, 'sanctum')
        ->postJson("http://e2eops.test/api/v1/leave/staff/{$staffLeaveId}/approve", [
            'actor_role' => 'hod',
            'decision' => 'approved',
            'remarks' => 'Approved by HOD',
        ])
        ->assertStatus(200);

    $cclRes = $this->actingAs($this->principal, 'sanctum')->postJson('http://e2eops.test/api/v1/leave/ccl', [
        'staff_user_id' => $this->lecturer->id,
        'duty_date' => now()->subDays(5)->toDateString(),
        'earned_days' => 1.0,
        'valid_until' => now()->addMonths(3)->toDateString(),
        'reason' => 'Duty on weekend event',
    ]);
    $cclRes->assertStatus(201);

    $this->actingAs($this->principal, 'sanctum')
        ->getJson('http://e2eops.test/api/v1/leave/ccl')
        ->assertStatus(200);

    // 4. Office
    $officeReqRes = $this->actingAs($this->studentUser, 'sanctum')->postJson('http://e2eops.test/api/v1/office/requests', [
        'student_id' => $this->studentRecord->id,
        'request_type' => 'bonafide',
        'purpose' => 'Passport application',
    ]);
    $officeReqRes->assertStatus(201);
    $officeReqId = $officeReqRes->json('data.id');

    $this->actingAs($this->principal, 'sanctum')
        ->getJson('http://e2eops.test/api/v1/office/requests')
        ->assertStatus(200);

    $reviewOfficeRes = $this->actingAs($this->principal, 'sanctum')
        ->patchJson("http://e2eops.test/api/v1/office/requests/{$officeReqId}/review", [
            'status' => 'issued',
            'remarks' => 'Certificate issued successfully',
        ]);
    $reviewOfficeRes->assertStatus(200);
    $serialNumber = $reviewOfficeRes->json('data.serial_number');
    expect($serialNumber)->toStartWith('CERT-');

    $this->actingAs($this->principal, 'sanctum')
        ->getJson('http://e2eops.test/api/v1/office/settings')
        ->assertStatus(200);

    $this->actingAs($this->principal, 'sanctum')
        ->patchJson('http://e2eops.test/api/v1/office/settings', [
            'settings' => [
                'institution_name' => 'Operations College Updated',
            ],
        ])
        ->assertStatus(200);

    // 5. License Enforcement
    License::where('tenant_id', $this->tenant->id)->update([
        'modules' => ['academics', 'attendance', 'mentoring', 'communication', 'leave', 'assessment'], // removed 'office'
    ]);
    Cache::flush();
    $this->tenant->refresh();
    $this->tenantContext->setTenant($this->tenant);

    $this->actingAs($this->principal, 'sanctum')
        ->getJson('http://e2eops.test/api/v1/office/requests')
        ->assertStatus(403)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJson([
            'type' => ProblemDetails::type('module-not-licensed'),
            'title' => 'Module Not Licensed',
            'status' => 403,
            'detail' => 'The module [office] is not enabled under your institutional licence.',
        ]);
});
