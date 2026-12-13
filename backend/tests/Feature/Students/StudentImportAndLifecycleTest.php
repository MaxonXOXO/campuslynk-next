<?php

declare(strict_types=1);

use App\Core\Audit\Savepoint;
use App\Core\Tenancy\Services\TenantProvisioner;
use App\Core\Tenancy\TenantContext;
use App\Modules\Identity\Models\PersonalAccessToken;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserIdentifier;
use App\Modules\Organisation\Models\AcademicYear;
use App\Modules\Organisation\Models\Batch;
use App\Modules\Organisation\Models\Department;
use App\Modules\Organisation\Models\Institution;
use App\Modules\Organisation\Models\Program;
use App\Modules\Organisation\Models\Regulation;
use App\Modules\Organisation\Models\Stream;
use App\Modules\Students\Jobs\CommitStudentImportJob;
use App\Modules\Students\Models\Student;
use App\Modules\Students\Models\StudentImportBatch;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Tenancy\TenancyTestHelper;

uses(TenancyTestHelper::class);

beforeEach(function (): void {
    $this->purgeAllTenantDatabases();
});

afterEach(function (): void {
    $this->purgeAllTenantDatabases();
});

function actAsStudentActor(User $user): void
{
    app('auth')->forgetGuards();
    $user->withAccessToken(new PersonalAccessToken(['abilities' => ['*']]));
    test()->actingAs($user, 'sanctum');
}

function seedStudentsTestContext(): array
{
    config(['app_profile.deploy_profile' => 'cloud']);

    $tenant = app(TenantProvisioner::class)->provision(
        'tenant_students_pr1',
        'Students PR1 Poly',
        'students-pr1.test',
        'cloud',
    );
    app(TenantContext::class)->setTenant($tenant);

    $institution = Institution::query()->first() ?? Institution::query()->create([
        'name' => 'Students PR1 Poly',
        'code' => 'SPR1',
        'scope_label' => 'inst',
    ]);

    $stream = Stream::query()->create([
        'code' => 'AIDED',
        'name' => 'Aided',
        'is_active' => true,
    ]);

    $deptAu = Department::query()->create([
        'stream_id' => $stream->id,
        'code' => 'AU',
        'name' => 'Automobile Engineering',
        'scope_label' => 'dept_au',
        'is_general' => false,
        'is_active' => true,
    ]);

    $deptMe = Department::query()->create([
        'stream_id' => $stream->id,
        'code' => 'ME',
        'name' => 'Mechanical Engineering',
        'scope_label' => 'dept_me',
        'is_general' => false,
        'is_active' => true,
    ]);

    $reg = Regulation::query()->create([
        'code' => 'REV2021',
        'name' => 'Revision 2021',
        'is_active' => true,
    ]);

    $year = AcademicYear::query()->create([
        'code' => '2024-25',
        'start_date' => '2024-06-01',
        'end_date' => '2025-05-31',
        'is_current' => true,
    ]);

    $progAu = Program::query()->create([
        'department_id' => $deptAu->id,
        'regulation_id' => $reg->id,
        'code' => 'DIP_AU',
        'name' => 'Diploma in Automobile Engineering',
        'duration_semesters' => 6,
        'is_active' => true,
    ]);

    $progMe = Program::query()->create([
        'department_id' => $deptMe->id,
        'regulation_id' => $reg->id,
        'code' => 'DIP_ME',
        'name' => 'Diploma in Mechanical Engineering',
        'duration_semesters' => 6,
        'is_active' => true,
    ]);

    $batchAu = Batch::query()->create([
        'home_department_id' => $deptAu->id,
        'managing_department_id' => $deptAu->id,
        'program_id' => $progAu->id,
        'academic_year_id' => $year->id,
        'regulation_id' => $reg->id,
        'name' => 'AU 2024-2027',
        'entry_type' => 'regular',
        'scope_label' => 'b_au_2024',
        'home_path' => 'inst.dept_au.b_au_2024',
        'managing_path' => 'inst.dept_au.b_au_2024',
        'current_semester' => 4,
        'status' => 'active',
    ]);

    $batchMe = Batch::query()->create([
        'home_department_id' => $deptMe->id,
        'managing_department_id' => $deptMe->id,
        'program_id' => $progMe->id,
        'academic_year_id' => $year->id,
        'regulation_id' => $reg->id,
        'name' => 'ME 2024-2027',
        'entry_type' => 'regular',
        'scope_label' => 'b_me_2024',
        'home_path' => 'inst.dept_me.b_me_2024',
        'managing_path' => 'inst.dept_me.b_me_2024',
        'current_semester' => 4,
        'status' => 'active',
    ]);

    $createActor = function (string $name, string $roleKey, string $scopeType, $scopeModel): User {
        $u = User::query()->create([
            'type' => 'staff',
            'name' => $name,
            'email' => strtolower(str_replace(' ', '.', $name)).'@test.local',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
            'must_change_password' => false,
        ]);
        $role = Role::query()->where('key', $roleKey)->firstOrFail();
        RoleAssignment::query()->create([
            'user_id' => $u->id,
            'role_id' => $role->id,
            'scope_type' => $scopeType,
            'scope_id' => $scopeModel->id,
            'scope_label' => $scopeModel->scope_label,
            'is_singleton' => $role->is_singleton,
            'valid_from' => Carbon::now()->subDay(),
            'is_active' => true,
        ]);

        return $u;
    };

    return [
        'tenant' => $tenant,
        'institution' => $institution,
        'deptAu' => $deptAu,
        'deptMe' => $deptMe,
        'batchAu' => $batchAu,
        'batchMe' => $batchMe,
        'principal' => $createActor('Principal One', 'principal', 'institution', $institution),
        'hodAu' => $createActor('HOD AU', 'hod', 'department', $deptAu),
        'tutorAu' => $createActor('Tutor AU', 'tutor', 'batch', $batchAu),
    ];
}

it('validates real-data edge cases on import preview, commits idempotently with audit attribution, and issues one-time credentials', function (): void {
    $ctx = seedStudentsTestContext();
    $batchAu = $ctx['batchAu'];
    $principal = $ctx['principal'];

    actAsStudentActor($principal);

    $csv = implode("\n", [
        'admission_number,name,admission_type,admission_year,registration_number,roll_number,sbte_number,email,phone,date_of_birth,date_of_joining,gender,quota,guardian_name,guardian_relationship,guardian_mobile',
        '3966/23,Arjun Nair,Regular,, ,1,SBTE001,,+91 75608 56757,2006-05-10,2024-07-01,Male,GN,Nair Sr,Father,88917 43041',
        '4288/25,Meera LET,LET,, ,2,SBTE002,meera@carmelpoly.in,89438767,,,,FW,,,',
        '4289/25,Dup SBTE Student,Regular,, ,3,SBTE001,,,,,,,,,',
        '4290/25,Bad Date Student,Regular,, ,4,,bad-date@example.com,,31/02/2025,,,,,,',
    ]);

    $file = UploadedFile::fake()->createWithContent('students.csv', $csv);

    $previewRes = $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->post('/api/v1/student-imports/preview', [
            'batch_id' => $batchAu->id,
            'file' => $file,
        ]);

    $previewRes->assertCreated();
    $batchData = $previewRes->json('data.batch');
    $importBatchId = $batchData['id'];

    expect($batchData['total_rows'])->toBe(4);
    expect($batchData['warning_rows'])->toBe(2);
    expect($batchData['duplicate_rows'])->toBe(1);
    expect($batchData['invalid_rows'])->toBe(1);

    Queue::fake();
    $commit1 = $this->withHeaders([
        'X-Tenant' => $ctx['tenant']->slug,
        'Idempotency-Key' => 'idem-student-commit-1',
    ])->postJson("/api/v1/student-imports/{$importBatchId}/commit");

    $commit1->assertStatus(202);
    Queue::assertPushed(CommitStudentImportJob::class, 1);

    $commit2 = $this->withHeaders([
        'X-Tenant' => $ctx['tenant']->slug,
        'Idempotency-Key' => 'idem-student-commit-1',
    ])->postJson("/api/v1/student-imports/{$importBatchId}/commit");

    $commit2->assertStatus(202);
    Queue::assertPushed(CommitStudentImportJob::class, 1);

    $job = new CommitStudentImportJob($importBatchId, $principal->id);
    app()->call([$job, 'handle']);

    $importBatch = StudentImportBatch::query()->findOrFail($importBatchId);
    expect($importBatch->status)->toBe('completed');
    expect($importBatch->created_count)->toBe(2);

    $arjun = Student::query()->where('admission_number', '3966/23')->firstOrFail();
    expect($arjun->registration_number)->toBe('24AU3966');
    expect($arjun->phone)->toBe('7560856757');
    expect(UserIdentifier::query()->where('user_id', $arjun->user_id)->where('kind', 'mobile')->exists())->toBeFalse();

    $meera = Student::query()->where('admission_number', '4288/25')->firstOrFail();
    expect($meera->registration_number)->toBe('24AU4288L');
    expect($meera->admission_year)->toBe(2025);
    expect($meera->phone)->toBeNull();
    expect($meera->activeEnrollment?->batch_id)->toBe($batchAu->id);

    $issueRes = $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->postJson("/api/v1/student-imports/{$importBatchId}/issue-credentials");

    $issueRes->assertOk();
    expect($issueRes->json('data.issued_count'))->toBe(2);
    $creds = $issueRes->json('data.credentials');
    expect($creds)->toHaveCount(2);
    $arjunCred = collect($creds)->firstWhere('admission_number', '3966/23');
    expect($arjunCred['temporary_password'])->not->toBeEmpty();

    $auditDump = json_encode(DB::connection('tenant')->table('activity_log')->get());
    expect($auditDump)->not->toContain($arjunCred['temporary_password']);

    User::query()->whereKey($arjun->user_id)->update(['last_login_at' => now()]);
    $reissueRes = $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->postJson("/api/v1/student-imports/{$importBatchId}/issue-credentials");
    $reissueRes->assertOk();
    expect($reissueRes->json('data.issued_count'))->toBe(1);
    expect($reissueRes->json('data.skipped_already_logged_in'))->toBe(1);
});

it('enforces permission scoping for HOD and Tutor and keeps student identifiers consistent on update', function (): void {
    $ctx = seedStudentsTestContext();

    actAsStudentActor($ctx['hodAu']);
    $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->postJson('/api/v1/students', [
            'batch_id' => $ctx['batchMe']->id,
            'name' => 'Wrong Dept Student',
            'admission_number' => '5001/24',
        ])
        ->assertForbidden();

    actAsStudentActor($ctx['tutorAu']);
    $createRes = $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->postJson('/api/v1/students', [
            'batch_id' => $ctx['batchAu']->id,
            'name' => 'Direct Student',
            'admission_number' => '5002/24',
            'sbte_number' => 'SBTE5002',
        ]);
    $createRes->assertCreated();
    $studentId = $createRes->json('data.id');

    $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->patchJson("/api/v1/students/{$studentId}", [
            'sbte_number' => 'SBTE5002-REV',
        ])
        ->assertOk();

    $student = Student::query()->findOrFail($studentId);
    expect($student->sbte_number)->toBe('SBTE5002-REV');
    expect(
        UserIdentifier::query()
            ->where('user_id', $student->user_id)
            ->where('kind', 'sbte_number')
            ->value('value')
    )->toBe('SBTE5002-REV');

    $afterFailure = DB::connection('tenant')->transaction(function () use ($student): string {
        $failed = Savepoint::attempt(function () use ($student): void {
            DB::connection('tenant')->table('students')->insert([
                'id' => $student->id,
                'user_id' => $student->user_id,
                'home_department_id' => $student->home_department_id,
                'admission_number' => 'DUP',
                'registration_number' => 'DUP',
                'admission_year' => 2024,
                'admission_type' => 'regular',
            ]);
        });
        expect($failed)->toBeNull();

        return (string) DB::connection('tenant')->table('students')->where('id', $student->id)->value('admission_number');
    });
    expect($afterFailure)->toBe('5002/24');
});
