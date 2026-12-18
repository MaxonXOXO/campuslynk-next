<?php

declare(strict_types=1);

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
use App\Modules\Students\Models\BatchEnrollment;
use App\Modules\Students\Models\Student;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Tenancy\TenancyTestHelper;

uses(TenancyTestHelper::class);

beforeEach(function () {
    $this->purgeAllTenantDatabases();
    $this->provisioner = app(TenantProvisioner::class);
    $this->tenantContext = app(TenantContext::class);

    $this->tenant = $this->provisioner->provision('tenant_e2e_acad', 'E2E Academic College', 'e2eacad.test', 'cloud');
    $this->tenantContext->setTenant($this->tenant);

    License::where('tenant_id', $this->tenant->id)->update([
        'modules' => ['academics', 'attendance', 'mentoring', 'communication', 'leave', 'assessment', 'office'],
    ]);

    app(RbacBaselineSeeder::class)->run();
    app(KeralaPolytechnicProfileSeeder::class)->run();
    Artisan::call('permissions:sync');

    $this->principal = User::create([
        'type' => 'staff',
        'name' => 'Dr. E2E Principal',
        'email' => 'principal@e2eacad.test',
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

    $this->studentUser = User::create([
        'type' => 'student',
        'name' => 'John E2E Student',
        'email' => 'student@e2eacad.test',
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
    $department = Department::findOrFail($program->department_id);
    $regulation = Regulation::firstOrFail();
    $academicYear = AcademicYear::firstOrFail();
    $batch = app(CreateBatchAction::class)->execute(
        programId: $program->id,
        homeDepartmentId: $department->id,
        academicYearId: $academicYear->id,
        regulationId: $regulation->id,
        name: 'CE 2026-2029 S1',
    );

    $this->studentRecord = Student::create([
        'user_id' => $this->studentUser->id,
        'home_department_id' => $department->id,
        'admission_number' => 'ADM2026999',
        'registration_number' => 'REG2026999',
        'admission_year' => 2026,
        'admission_type' => 'regular',
    ]);

    BatchEnrollment::create([
        'student_id' => $this->studentRecord->id,
        'batch_id' => $batch->id,
        'roll_number' => 1,
        'is_active' => true,
        'enrolled_at' => now()->subMonths(2),
    ]);

    $this->departmentId = $department->id;
    $this->regulationId = $regulation->id;
    $this->academicYearId = $academicYear->id;
    $this->batchId = $batch->id;
});

afterEach(function () {
    $this->tenantContext->forget();
    $this->purgeAllTenantDatabases();
});

test('academic lifecycle e2e flow across courses offerings attendance and assessment', function () {
    // 1. POST /academics/courses (theory and practicum)
    $theoryCourseResp = $this->actingAs($this->principal, 'sanctum')->postJson('http://e2eacad.test/api/v1/academics/courses', [
        'regulation_id' => $this->regulationId,
        'department_id' => $this->departmentId,
        'code' => 'CS101',
        'name' => 'Intro to Computer Science',
        'course_type' => 'theory',
        'semester' => 1,
        'credits' => 4.0,
        'hours_per_week' => 4,
    ]);
    $theoryCourseResp->assertStatus(201);
    $theoryCourseId = $theoryCourseResp->json('data.id');

    $practicumCourseResp = $this->actingAs($this->principal, 'sanctum')->postJson('http://e2eacad.test/api/v1/academics/courses', [
        'regulation_id' => $this->regulationId,
        'department_id' => $this->departmentId,
        'code' => 'CS102L',
        'name' => 'Programming Practicum',
        'course_type' => 'practicum',
        'semester' => 1,
        'credits' => 2.0,
        'hours_per_week' => 3,
    ]);
    $practicumCourseResp->assertStatus(201);
    $practicumCourseId = $practicumCourseResp->json('data.id');

    // GET /academics/courses & PATCH /academics/courses/{id}
    $this->actingAs($this->principal, 'sanctum')->getJson('http://e2eacad.test/api/v1/academics/courses')
        ->assertStatus(200)
        ->assertJsonFragment(['code' => 'CS101']);

    $this->actingAs($this->principal, 'sanctum')->patchJson("http://e2eacad.test/api/v1/academics/courses/{$theoryCourseId}", [
        'name' => 'Introduction to Computer Science Updated',
    ])->assertStatus(200)
        ->assertJsonFragment(['name' => 'Introduction to Computer Science Updated']);

    // 2. POST /academics/offerings
    $offeringResp = $this->actingAs($this->principal, 'sanctum')->postJson('http://e2eacad.test/api/v1/academics/offerings', [
        'academic_year_id' => $this->academicYearId,
        'batch_id' => $this->batchId,
        'course_id' => $theoryCourseId,
        'semester' => 1,
        'status' => 'active',
    ]);
    $offeringResp->assertStatus(201);
    $offeringId = $offeringResp->json('data.id');

    // 3. POST /academics/assignments
    $assignmentResp = $this->actingAs($this->principal, 'sanctum')->postJson('http://e2eacad.test/api/v1/academics/assignments', [
        'course_offering_id' => $offeringId,
        'staff_user_id' => $this->principal->id,
        'role' => 'primary',
    ]);
    $assignmentResp->assertStatus(201);

    // 4. POST /academics/timetable
    $timetableResp = $this->actingAs($this->principal, 'sanctum')->postJson('http://e2eacad.test/api/v1/academics/timetable', [
        'academic_year_id' => $this->academicYearId,
        'batch_id' => $this->batchId,
        'course_offering_id' => $offeringId,
        'staff_user_id' => $this->principal->id,
        'day_of_week' => 1,
        'period_number' => 1,
        'start_time' => '09:00',
        'end_time' => '10:00',
        'room' => 'LH-101',
    ]);
    $timetableResp->assertStatus(201);

    // 5. POST /academics/calendar
    $calendarResp = $this->actingAs($this->principal, 'sanctum')->postJson('http://e2eacad.test/api/v1/academics/calendar', [
        'academic_year_id' => $this->academicYearId,
        'department_id' => $this->departmentId,
        'title' => 'Semester Commencement',
        'event_type' => 'academic',
        'start_date' => now()->toDateString(),
        'end_date' => now()->toDateString(),
    ]);
    $calendarResp->assertStatus(201);

    // 6. GET /academics/offerings/{id}/classroom -> assert 200 and keys
    $classroomResp = $this->actingAs($this->principal, 'sanctum')->getJson("http://e2eacad.test/api/v1/academics/offerings/{$offeringId}/classroom");
    $classroomResp->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                'offering',
                'assignments',
                'students',
                'timetable_slots',
            ],
        ]);

    // 7. Attendance: POST /attendance/sessions, GET /attendance/sessions, GET /attendance/summary
    $attendanceStoreResp = $this->actingAs($this->principal, 'sanctum')->postJson('http://e2eacad.test/api/v1/attendance/sessions', [
        'course_offering_id' => $offeringId,
        'batch_id' => $this->batchId,
        'session_date' => now()->toDateString(),
        'period_number' => 1,
        'topics_covered' => 'Introduction and Overview',
        'records' => [
            [
                'student_id' => $this->studentRecord->id,
                'status' => 'present',
                'remarks' => 'On time',
            ],
        ],
    ]);
    $attendanceStoreResp->assertStatus(201);

    $this->actingAs($this->principal, 'sanctum')->getJson("http://e2eacad.test/api/v1/attendance/sessions?course_offering_id={$offeringId}")
        ->assertStatus(200);

    $this->actingAs($this->principal, 'sanctum')->getJson("http://e2eacad.test/api/v1/attendance/summary?batch_id={$this->batchId}&semester=1")
        ->assertStatus(200);

    // 8. Assessment: schemes, items, scores, cia calculation, approval
    $this->actingAs($this->principal, 'sanctum')->getJson("http://e2eacad.test/api/v1/assessment/schemes?regulation_id={$this->regulationId}&course_type=theory")
        ->assertStatus(200);

    $this->tenantContext->setTenant($this->tenant);

    $component = DB::connection('tenant')->table('assessment_components')->first();
    if ($component === null) {
        $schemeId = (string) Str::ulid();
        DB::connection('tenant')->table('assessment_schemes')->insert([
            'id' => $schemeId,
            'regulation_id' => $this->regulationId,
            'code' => 'r21_theory_test',
            'name' => 'R21 Theory Test Scheme',
            'course_type' => 'theory',
            'max_cia' => 50.00,
            'max_ese' => 75.00,
            'max_total' => 125.00,
            'pass_rules_json' => json_encode(['min_cia' => 20.00, 'min_ese' => 30.00, 'min_total' => 50.00]),
            'rounding_rule_json' => json_encode(['mode' => 'round_half_up', 'step' => 1.0]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $componentId = (string) Str::ulid();
        DB::connection('tenant')->table('assessment_components')->insert([
            'id' => $componentId,
            'assessment_scheme_id' => $schemeId,
            'code' => 'tests',
            'name' => 'Internal Tests',
            'weight_max' => 40.00,
            'entry_mode' => 'item_average',
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    } else {
        $componentId = (string) $component->id;
    }

    $itemResp = $this->actingAs($this->principal, 'sanctum')->postJson('http://e2eacad.test/api/v1/assessment/items', [
        'assessment_component_id' => $componentId,
        'course_offering_id' => $offeringId,
        'title' => 'Internal Test 1',
        'max_marks' => 20,
        'item_date' => now()->toDateString(),
    ]);
    $itemResp->assertStatus(201);
    $itemId = $itemResp->json('data.id');

    $this->actingAs($this->principal, 'sanctum')->postJson('http://e2eacad.test/api/v1/assessment/scores/bulk', [
        'assessment_item_id' => $itemId,
        'scores' => [
            [
                'student_id' => $this->studentRecord->id,
                'marks_obtained' => 18,
                'is_absent' => false,
            ],
        ],
    ])->assertStatus(200);

    $this->actingAs($this->principal, 'sanctum')->postJson('http://e2eacad.test/api/v1/assessment/cia/calculate', [
        'course_offering_id' => $offeringId,
    ])->assertStatus(200);

    $this->actingAs($this->principal, 'sanctum')->getJson("http://e2eacad.test/api/v1/assessment/cia?course_offering_id={$offeringId}")
        ->assertStatus(200);

    $this->actingAs($this->principal, 'sanctum')->postJson('http://e2eacad.test/api/v1/assessment/cia/approval', [
        'batch_id' => $this->batchId,
        'semester' => 1,
        'action' => 'submit',
        'remarks' => 'Submitted for review',
    ])->assertStatus(200);

    // 9. Student and Parent Portals
    $this->actingAs($this->studentUser, 'sanctum')->getJson('http://e2eacad.test/api/v1/students/my-overview')
        ->assertStatus(200);

    $this->actingAs($this->principal, 'sanctum')->getJson("http://e2eacad.test/api/v1/students/parent-overview?student_id={$this->studentRecord->id}")
        ->assertStatus(200);
});
