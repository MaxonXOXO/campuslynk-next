<?php

declare(strict_types=1);

namespace Tests\Feature\Workspaces;

use App\Core\Tenancy\Services\TenantProvisioner;
use App\Core\Tenancy\TenantContext;
use App\Modules\Identity\Actions\ReplaceRoleAction;
use App\Modules\Identity\Middleware\RequirePermission;
use App\Modules\Identity\Models\ImpersonationSession;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use App\Modules\Organisation\Database\Seeders\KeralaPolytechnicProfileSeeder;
use App\Modules\Organisation\Models\AcademicYear;
use App\Modules\Organisation\Models\Batch;
use App\Modules\Organisation\Models\Department;
use App\Modules\Organisation\Models\DepartmentSemesterGovernance;
use App\Modules\Organisation\Models\Program;
use App\Modules\Organisation\Models\Regulation;
use App\Modules\Students\Models\BatchEnrollment;
use App\Modules\Students\Models\Student;
use App\Modules\Students\Models\StudentImportBatch;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Tenancy\TenancyTestHelper;
use Tests\TestCase;

uses(TenancyTestHelper::class);

beforeEach(function () {
    $this->purgeAllTenantDatabases();
    $this->provisioner = app(TenantProvisioner::class);
    $this->tenantContext = app(TenantContext::class);
});

afterEach(function () {
    $this->purgeAllTenantDatabases();
});

function provisionW1a3Tenant(TestCase $test, string $slug, string $host): array
{
    config(['app_profile.deploy_profile' => 'cloud']);
    $tenant = $test->provisioner->provision($slug, 'W1a3 Poly', $host, 'cloud');
    $test->tenantContext->setTenant($tenant);
    app(KeralaPolytechnicProfileSeeder::class)->run();

    $ce = Department::where('code', 'CE')->firstOrFail();
    $genAided = Department::where('code', 'GEN_AIDED')->firstOrFail();
    $me = Department::where('code', 'ME')->firstOrFail();
    $dce = Program::where('code', 'DCE')->firstOrFail();
    $dme = Program::where('code', 'DME')->firstOrFail();
    $reg2026 = Regulation::where('code', 'REV2026')->firstOrFail();
    $ay2026 = AcademicYear::query()->orderByDesc('start_date')->first()
        ?? AcademicYear::create([
            'label' => '2026-2027',
            'start_date' => '2026-06-01',
            'end_date' => '2027-05-31',
            'is_current' => true,
        ]);

    DepartmentSemesterGovernance::updateOrCreate(
        ['home_department_id' => $ce->id, 'semester_from' => 1, 'semester_to' => 2],
        ['managing_department_id' => $genAided->id]
    );

    $ceS1Batch = Batch::create([
        'program_id' => $dce->id,
        'home_department_id' => $ce->id,
        'managing_department_id' => $genAided->id,
        'academic_year_id' => $ay2026->id,
        'regulation_id' => $reg2026->id,
        'name' => 'CE 2026 S1',
        'entry_type' => 'regular',
        'current_semester' => 1,
        'status' => 'active',
        'scope_label' => 'b_ce_2026_s1',
        'home_path' => "i_carmel.s_aided.{$ce->scope_label}.b_ce_2026_s1",
        'managing_path' => "i_carmel.s_aided.{$genAided->scope_label}.b_ce_2026_s1",
    ]);

    $ceS3Batch = Batch::create([
        'program_id' => $dce->id,
        'home_department_id' => $ce->id,
        'managing_department_id' => $ce->id,
        'academic_year_id' => $ay2026->id,
        'regulation_id' => $reg2026->id,
        'name' => 'CE 2025 S3',
        'entry_type' => 'regular',
        'current_semester' => 3,
        'status' => 'active',
        'scope_label' => 'b_ce_2025_s3',
        'home_path' => "i_carmel.s_aided.{$ce->scope_label}.b_ce_2025_s3",
        'managing_path' => "i_carmel.s_aided.{$ce->scope_label}.b_ce_2025_s3",
    ]);

    $meS3Batch = Batch::create([
        'program_id' => $dme->id,
        'home_department_id' => $me->id,
        'managing_department_id' => $me->id,
        'academic_year_id' => $ay2026->id,
        'regulation_id' => $reg2026->id,
        'name' => 'ME 2025 S3',
        'entry_type' => 'regular',
        'current_semester' => 3,
        'status' => 'active',
        'scope_label' => 'b_me_2025_s3',
        'home_path' => "i_carmel.s_aided.{$me->scope_label}.b_me_2025_s3",
        'managing_path' => "i_carmel.s_aided.{$me->scope_label}.b_me_2025_s3",
    ]);

    return compact('tenant', 'ce', 'genAided', 'me', 'ceS1Batch', 'ceS3Batch', 'meS3Batch');
}

function makeStaffWithRole(string $email, string $name, string $roleKey, string $scopeType, string $scopeLabel, ?string $scopeId = null): array
{
    $user = User::create([
        'type' => 'staff',
        'name' => $name,
        'email' => $email,
        'password' => Hash::make('Password123!'),
        'status' => 'active',
        'must_change_password' => false,
    ]);
    $role = Role::where('key', $roleKey)->firstOrFail();
    $assignment = RoleAssignment::create([
        'user_id' => $user->id,
        'role_id' => $role->id,
        'scope_type' => $scopeType,
        'scope_id' => $scopeId,
        'scope_label' => $scopeLabel,
        'is_singleton' => (bool) $role->is_singleton,
        'is_active' => true,
        'valid_from' => Carbon::now()->subDay(),
    ]);
    $token = $user->createToken('test')->plainTextToken;

    return [$user, $token, $assignment];
}

function enrollStudentInBatch(Batch $batch, string $regNo, bool $active = true): Student
{
    $user = User::create([
        'type' => 'student',
        'name' => "Student {$regNo}",
        'registration_number' => $regNo,
        'password' => Hash::make('Password123!'),
        'status' => 'active',
        'must_change_password' => false,
    ]);

    $student = Student::create([
        'user_id' => $user->id,
        'home_department_id' => $batch->home_department_id,
        'admission_number' => "ADM-{$regNo}",
        'registration_number' => $regNo,
        'admission_type' => 'regular',
        'admission_year' => 2026,
    ]);

    BatchEnrollment::create([
        'student_id' => $student->id,
        'batch_id' => $batch->id,
        'is_active' => $active,
        'enrolled_at' => Carbon::now()->subDay(),
        'ended_at' => $active ? null : Carbon::now(),
    ]);

    return $student;
}

describe('PR W1a-3 — Counts, Coordinator Permissions, Impersonation Metadata & Default-Deny', function () {
    it('returns scoped active_students_count on GET /batches using one grouped query and omits it on show', function () {
        $ctx = provisionW1a3Tenant($this, 'tenant_w1a3_cnt', 'w1a3cnt.test');
        try {
            [, $ceHodToken] = makeStaffWithRole('cehod@w1a3cnt.test', 'CE HOD', 'hod', 'department', $ctx['ce']->scope_label, $ctx['ce']->id);
            enrollStudentInBatch($ctx['ceS1Batch'], 'REG-S1-1', true);
            enrollStudentInBatch($ctx['ceS1Batch'], 'REG-S1-2', true);
            enrollStudentInBatch($ctx['ceS1Batch'], 'REG-S1-ENDED', false);
            enrollStudentInBatch($ctx['ceS3Batch'], 'REG-S3-1', true);
            enrollStudentInBatch($ctx['meS3Batch'], 'REG-ME-1', true);

            $enrollmentQueries = 0;
            Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$enrollmentQueries): void {
                if (str_contains($query->sql, 'batch_enrollments')) {
                    $enrollmentQueries++;
                }
            });

            $res = $this->withHeaders(['Authorization' => "Bearer {$ceHodToken}", 'X-Tenant' => 'tenant_w1a3_cnt'])
                ->getJson('http://w1a3cnt.test/api/v1/batches')
                ->assertStatus(200);

            expect($enrollmentQueries)->toBe(1);

            $byId = collect($res->json('data'))->keyBy('id');
            expect($byId->has($ctx['meS3Batch']->id))->toBeFalse()
                ->and($byId[$ctx['ceS1Batch']->id]['active_students_count'])->toBe(2)
                ->and($byId[$ctx['ceS3Batch']->id]['active_students_count'])->toBe(1);

            $showRes = $this->withHeaders(['Authorization' => "Bearer {$ceHodToken}", 'X-Tenant' => 'tenant_w1a3_cnt'])
                ->getJson("http://w1a3cnt.test/api/v1/batches/{$ctx['ceS1Batch']->id}")
                ->assertStatus(200);

            expect($showRes->json('data'))->not->toHaveKey('active_students_count');
        } finally {
            $this->tenantContext->forget();
        }
    });

    it('grants gen_dept_coordinator student permissions on S1/S2 only and refuses branch HOD on S1/S2', function () {
        $ctx = provisionW1a3Tenant($this, 'tenant_w1a3_gen', 'w1a3gen.test');
        try {
            [, $genToken] = makeStaffWithRole('gen@w1a3gen.test', 'Gen Coord', 'gen_dept_coordinator', 'department', $ctx['genAided']->scope_label, $ctx['genAided']->id);
            [, $ceHodToken] = makeStaffWithRole('cehod@w1a3gen.test', 'CE HOD', 'hod', 'department', $ctx['ce']->scope_label, $ctx['ce']->id);
            $s3Student = enrollStudentInBatch($ctx['ceS3Batch'], 'REG-S3-EXIST', true);

            // Gen Dept Coordinator allowed on S1 batch: create, view, update, issue credentials, import preview
            $created = $this->withHeaders(['Authorization' => "Bearer {$genToken}", 'X-Tenant' => 'tenant_w1a3_gen'])
                ->postJson('http://w1a3gen.test/api/v1/students', [
                    'batch_id' => $ctx['ceS1Batch']->id,
                    'name' => 'S1 Student One',
                    'admission_number' => 'ADM-S1-NEW',
                    'registration_number' => 'REG-S1-NEW',
                    'admission_type' => 'regular',
                    'admission_year' => 2026,
                ])
                ->assertStatus(201);

            $s1StudentId = $created->json('data.id');

            $this->withHeaders(['Authorization' => "Bearer {$genToken}", 'X-Tenant' => 'tenant_w1a3_gen'])
                ->getJson("http://w1a3gen.test/api/v1/students?batch_id={$ctx['ceS1Batch']->id}")
                ->assertStatus(200);

            $this->withHeaders(['Authorization' => "Bearer {$genToken}", 'X-Tenant' => 'tenant_w1a3_gen'])
                ->patchJson("http://w1a3gen.test/api/v1/students/{$s1StudentId}", ['name' => 'S1 Student Updated'])
                ->assertStatus(200);

            $this->withHeaders(['Authorization' => "Bearer {$genToken}", 'X-Tenant' => 'tenant_w1a3_gen'])
                ->postJson("http://w1a3gen.test/api/v1/students/{$s1StudentId}/reset-credentials")
                ->assertStatus(200);

            $csv = UploadedFile::fake()->createWithContent('students.csv', "name,admission_number,registration_number,admission_type,admission_year\nImport S1,ADM-IMP-1,REG-IMP-1,regular,2026\n");
            $this->withHeaders(['Authorization' => "Bearer {$genToken}", 'X-Tenant' => 'tenant_w1a3_gen'])
                ->post('http://w1a3gen.test/api/v1/student-imports/preview', [
                    'batch_id' => $ctx['ceS1Batch']->id,
                    'file' => $csv,
                ])
                ->assertStatus(201);

            // Gen Dept Coordinator refused on branch S3 batch
            $this->withHeaders(['Authorization' => "Bearer {$genToken}", 'X-Tenant' => 'tenant_w1a3_gen'])
                ->postJson('http://w1a3gen.test/api/v1/students', [
                    'batch_id' => $ctx['ceS3Batch']->id,
                    'name' => 'Blocked S3',
                    'admission_number' => 'ADM-S3-BLK',
                    'admission_type' => 'regular',
                    'admission_year' => 2026,
                ])
                ->assertStatus(403);

            $this->withHeaders(['Authorization' => "Bearer {$genToken}", 'X-Tenant' => 'tenant_w1a3_gen'])
                ->patchJson("http://w1a3gen.test/api/v1/students/{$s3Student->id}", ['name' => 'Nope'])
                ->assertStatus(403);

            // Branch HOD can view S1 (home_path) but is refused on all S1 mutations
            $this->app['auth']->forgetGuards();
            $this->withHeaders(['Authorization' => "Bearer {$ceHodToken}", 'X-Tenant' => 'tenant_w1a3_gen'])
                ->getJson("http://w1a3gen.test/api/v1/students?batch_id={$ctx['ceS1Batch']->id}")
                ->assertStatus(200);

            $this->withHeaders(['Authorization' => "Bearer {$ceHodToken}", 'X-Tenant' => 'tenant_w1a3_gen'])
                ->postJson('http://w1a3gen.test/api/v1/students', [
                    'batch_id' => $ctx['ceS1Batch']->id,
                    'name' => 'HOD Blocked S1',
                    'admission_number' => 'ADM-HOD-S1',
                    'admission_type' => 'regular',
                    'admission_year' => 2026,
                ])
                ->assertStatus(403);

            $this->withHeaders(['Authorization' => "Bearer {$ceHodToken}", 'X-Tenant' => 'tenant_w1a3_gen'])
                ->postJson("http://w1a3gen.test/api/v1/students/{$s1StudentId}/reset-credentials")
                ->assertStatus(403);
        } finally {
            $this->tenantContext->forget();
        }
    });

    it('returns impersonation metadata on GET /me without secrets and handles stop idempotently for active, expired, and revoked sessions', function () {
        $ctx = provisionW1a3Tenant($this, 'tenant_w1a3_imp', 'w1a3imp.test');
        try {
            [$admin, $adminToken] = makeStaffWithRole('sa@w1a3imp.test', 'Super Admin Display', 'super_admin', 'institution', 'i_carmel');
            [$hod, $hodToken] = makeStaffWithRole('hod@w1a3imp.test', 'CE HOD', 'hod', 'department', $ctx['ce']->scope_label, $ctx['ce']->id);

            // Non-impersonated /me returns impersonation: null
            $this->withHeaders(['Authorization' => "Bearer {$hodToken}", 'X-Tenant' => 'tenant_w1a3_imp'])
                ->getJson('http://w1a3imp.test/api/v1/me')
                ->assertStatus(200)
                ->assertJsonPath('data.impersonation', null);

            // Start impersonation
            $this->app['auth']->forgetGuards();
            $start = $this->withHeaders(['Authorization' => "Bearer {$adminToken}", 'X-Tenant' => 'tenant_w1a3_imp'])
                ->postJson('http://w1a3imp.test/api/v1/impersonation', [
                    'user_id' => $hod->id,
                    'ticket' => 'INC-W1A3-1',
                    'reason' => 'Investigate W1a-3 impersonation metadata',
                    'duration_minutes' => 30,
                ])
                ->assertStatus(201);

            $impToken = $start->json('data.token');
            $this->app['auth']->forgetGuards();
            $sessionId = $start->json('data.session_id');

            $this->app['auth']->forgetGuards();
            $me = $this->withHeaders(['Authorization' => "Bearer {$impToken}", 'X-Tenant' => 'tenant_w1a3_imp'])
                ->getJson('http://w1a3imp.test/api/v1/me')
                ->assertStatus(200);

            $imp = $me->json('data.impersonation');
            expect($imp)->toBeArray()
                ->and($imp['active'])->toBeTrue()
                ->and($imp['session_id'])->toBe($sessionId)
                ->and($imp['read_only'])->toBeTrue()
                ->and($imp['expires_at'])->toBeString()
                ->and($imp['impersonator'])->toBe(['name' => 'Super Admin Display'])
                ->and($imp)->not->toHaveKey('token')
                ->and($imp)->not->toHaveKey('secret');

            // 1. Active stop succeeds idempotently
            $this->withHeaders(['Authorization' => "Bearer {$impToken}", 'X-Tenant' => 'tenant_w1a3_imp'])
                ->postJson('http://w1a3imp.test/api/v1/impersonation/stop')
                ->assertStatus(200);

            // 2. Expired session stop succeeds idempotently (never 401/500)
            $this->app['auth']->forgetGuards();
            $startExp = $this->withHeaders(['Authorization' => "Bearer {$adminToken}", 'X-Tenant' => 'tenant_w1a3_imp'])
                ->postJson('http://w1a3imp.test/api/v1/impersonation', [
                    'user_id' => $hod->id,
                    'ticket' => 'INC-W1A3-EXP',
                    'reason' => 'Test expired session stop idempotency',
                ])
                ->assertStatus(201);
            $expToken = $startExp->json('data.token');
            $this->tenantContext->setTenant($ctx['tenant']);
            ImpersonationSession::whereKey($startExp->json('data.session_id'))
                ->update(['expires_at' => Carbon::now()->subMinute()]);

            $this->app['auth']->forgetGuards();
            $this->withHeaders(['Authorization' => "Bearer {$expToken}", 'X-Tenant' => 'tenant_w1a3_imp'])
                ->postJson('http://w1a3imp.test/api/v1/impersonation/stop')
                ->assertStatus(200);

            // 3. Revoked session stop succeeds idempotently (never 401/500)
            $this->app['auth']->forgetGuards();
            $startRev = $this->withHeaders(['Authorization' => "Bearer {$adminToken}", 'X-Tenant' => 'tenant_w1a3_imp'])
                ->postJson('http://w1a3imp.test/api/v1/impersonation', [
                    'user_id' => $hod->id,
                    'ticket' => 'INC-W1A3-REV',
                    'reason' => 'Test revoked session stop idempotency',
                ])
                ->assertStatus(201);
            $revToken = $startRev->json('data.token');
            $this->tenantContext->setTenant($ctx['tenant']);
            ImpersonationSession::whereKey($startRev->json('data.session_id'))
                ->update(['ended_at' => Carbon::now()->subSeconds(5), 'ended_by' => 'revoked']);

            $this->app['auth']->forgetGuards();
            $this->withHeaders(['Authorization' => "Bearer {$revToken}", 'X-Tenant' => 'tenant_w1a3_imp'])
                ->postJson('http://w1a3imp.test/api/v1/impersonation/stop')
                ->assertStatus(200);
        } finally {
            $this->tenantContext->forget();
        }
    });

    it('enforces global default-deny impersonation restrictions across bypass_transaction, imports, role replace, and new routes', function () {
        $ctx = provisionW1a3Tenant($this, 'tenant_w1a3_dd', 'w1a3dd.test');
        try {
            [, $adminToken] = makeStaffWithRole('sa@w1a3dd.test', 'Super Admin', 'super_admin', 'institution', 'i_carmel');
            [$hod] = makeStaffWithRole('hod@w1a3dd.test', 'CE HOD', 'hod', 'department', $ctx['ce']->scope_label, $ctx['ce']->id);
            [$staffA] = makeStaffWithRole('staffa@w1a3dd.test', 'Staff A', 'lecturer', 'department', $ctx['ce']->scope_label, $ctx['ce']->id);
            $student = enrollStudentInBatch($ctx['ceS3Batch'], 'REG-DD-1', true);
            $importBatch = StudentImportBatch::create([
                'batch_id' => $ctx['ceS3Batch']->id,
                'uploaded_by_user_id' => $hod->id,
                'filename' => 'test.csv',
                'file_hash' => hash('sha256', 'test.csv'),
                'status' => 'previewed',
                'total_rows' => 1,
                'valid_rows' => 1,
                'error_rows' => 0,
            ]);

            // Register a brand-new mutating route with NO explicit impersonation middleware opt-in
            Route::prefix('api/v1')->middleware(['api', 'auth:sanctum'])->post('/_w1a3_unopted_mutation', fn (): JsonResponse => response()->json(['ok' => true]));

            $start = $this->withHeaders(['Authorization' => "Bearer {$adminToken}", 'X-Tenant' => 'tenant_w1a3_dd'])
                ->postJson('http://w1a3dd.test/api/v1/impersonation', [
                    'user_id' => $hod->id,
                    'ticket' => 'INC-W1A3-DD',
                    'reason' => 'Verify global default-deny impersonation middleware',
                ])
                ->assertStatus(201);
            $impToken = $start->json('data.token');
            $this->app['auth']->forgetGuards();

            // Credentials issuance (direct + audit.bypass_transaction import route)
            $this->withHeaders(['Authorization' => "Bearer {$impToken}", 'X-Tenant' => 'tenant_w1a3_dd'])
                ->postJson("http://w1a3dd.test/api/v1/students/{$student->id}/reset-credentials")
                ->assertStatus(403);

            $this->withHeaders(['Authorization' => "Bearer {$impToken}", 'X-Tenant' => 'tenant_w1a3_dd'])
                ->postJson("http://w1a3dd.test/api/v1/student-imports/{$importBatch->id}/issue-credentials")
                ->assertStatus(403);

            // Student import preview (audit.bypass_transaction) & commit
            $this->withHeaders(['Authorization' => "Bearer {$impToken}", 'X-Tenant' => 'tenant_w1a3_dd'])
                ->postJson('http://w1a3dd.test/api/v1/student-imports/preview', ['batch_id' => $ctx['ceS3Batch']->id])
                ->assertStatus(403);

            $this->withHeaders(['Authorization' => "Bearer {$impToken}", 'X-Tenant' => 'tenant_w1a3_dd'])
                ->postJson("http://w1a3dd.test/api/v1/student-imports/{$importBatch->id}/commit")
                ->assertStatus(403);

            // Role assignment & replace
            $this->withHeaders(['Authorization' => "Bearer {$impToken}", 'X-Tenant' => 'tenant_w1a3_dd'])
                ->postJson('http://w1a3dd.test/api/v1/role-assignments', [
                    'user_id' => $staffA->id,
                    'role_key' => 'tutor',
                    'scope_type' => 'batch',
                    'scope_label' => $ctx['ceS3Batch']->scope_label,
                ])
                ->assertStatus(403);

            $this->withHeaders(['Authorization' => "Bearer {$impToken}", 'X-Tenant' => 'tenant_w1a3_dd'])
                ->postJson('http://w1a3dd.test/api/v1/role-assignments/replace', [
                    'user_id' => $staffA->id,
                    'role_key' => 'tutor',
                    'scope_type' => 'batch',
                    'scope_label' => $ctx['ceS3Batch']->scope_label,
                    'reason' => 'Blocked under impersonation',
                ])
                ->assertStatus(403);

            // Newly registered mutating route blocked without opt-in
            $this->withHeaders(['Authorization' => "Bearer {$impToken}", 'X-Tenant' => 'tenant_w1a3_dd'])
                ->postJson('http://w1a3dd.test/api/v1/_w1a3_unopted_mutation')
                ->assertStatus(403);
        } finally {
            $this->tenantContext->forget();
        }
    });

    it('validates RequirePermission pipe syntax including malformed segments and ReplaceRoleAction same-day and future-dated boundaries', function () {
        $ctx = provisionW1a3Tenant($this, 'tenant_w1a3_p56', 'w1a3p56.test');
        try {
            [$principal, $prinToken] = makeStaffWithRole('prin@w1a3p56.test', 'Principal', 'principal', 'institution', 'i_carmel');
            [$ceHod] = makeStaffWithRole('cehod@w1a3p56.test', 'CE HOD', 'hod', 'department', $ctx['ce']->scope_label, $ctx['ce']->id);
            [$lecturer, $lectToken] = makeStaffWithRole('lect@w1a3p56.test', 'Lecturer', 'lecturer', 'department', $ctx['ce']->scope_label, $ctx['ce']->id);
            [$staffB] = makeStaffWithRole('staffb@w1a3p56.test', 'Staff B', 'lecturer', 'department', $ctx['ce']->scope_label, $ctx['ce']->id);
            [$staffC] = makeStaffWithRole('staffc@w1a3p56.test', 'Staff C', 'lecturer', 'department', $ctx['ce']->scope_label, $ctx['ce']->id);

            // RequirePermission "|" tests: neither (403), either (200), malformed ("|", " | ", "nonexistent | ")
            Route::prefix('api/v1')->middleware(['api', 'auth:sanctum', RequirePermission::class.':identity.role.assign|organisation.batch.create'])
                ->get('/_test_pipe_valid', fn (): JsonResponse => response()->json(['ok' => true]));
            Route::prefix('api/v1')->middleware(['api', 'auth:sanctum', RequirePermission::class.': | '])
                ->get('/_test_pipe_malformed_empty', fn (): JsonResponse => response()->json(['ok' => true]));
            Route::prefix('api/v1')->middleware(['api', 'auth:sanctum', RequirePermission::class.':identity.nonexistent | '])
                ->get('/_test_pipe_malformed_trailing', fn (): JsonResponse => response()->json(['ok' => true]));

            $this->withHeaders(['Authorization' => "Bearer {$lectToken}", 'X-Tenant' => 'tenant_w1a3_p56'])
                ->getJson('http://w1a3p56.test/api/v1/_test_pipe_valid')
                ->assertStatus(403);
            $this->withHeaders(['Authorization' => "Bearer {$lectToken}", 'X-Tenant' => 'tenant_w1a3_p56'])
                ->getJson('http://w1a3p56.test/api/v1/_test_pipe_malformed_empty')
                ->assertStatus(403);
            $this->withHeaders(['Authorization' => "Bearer {$lectToken}", 'X-Tenant' => 'tenant_w1a3_p56'])
                ->getJson('http://w1a3p56.test/api/v1/_test_pipe_malformed_trailing')
                ->assertStatus(403);

            $this->app['auth']->forgetGuards();
            $this->withHeaders(['Authorization' => "Bearer {$prinToken}", 'X-Tenant' => 'tenant_w1a3_p56'])
                ->getJson('http://w1a3p56.test/api/v1/_test_pipe_valid')
                ->assertStatus(200);
            $this->withHeaders(['Authorization' => "Bearer {$prinToken}", 'X-Tenant' => 'tenant_w1a3_p56'])
                ->getJson('http://w1a3p56.test/api/v1/_test_pipe_malformed_empty')
                ->assertStatus(403);

            // ReplaceRoleAction same-day handover (outgoing valid_from == now()) & future-dated valid_from boundary
            $this->tenantContext->setTenant($ctx['tenant']);
            $tutorRole = Role::where('key', 'tutor')->firstOrFail();
            RoleAssignment::create([
                'user_id' => $lecturer->id,
                'role_id' => $tutorRole->id,
                'scope_type' => 'batch',
                'scope_id' => $ctx['ceS3Batch']->id,
                'scope_label' => $ctx['ceS3Batch']->scope_label,
                'is_singleton' => true,
                'is_active' => true,
                'valid_from' => Carbon::now(),
            ]);

            $replaceAction = app(ReplaceRoleAction::class);
            $sameDay = $replaceAction->execute(
                assigner: $ceHod,
                targetUser: $staffB,
                targetRole: $tutorRole,
                scopeType: 'batch',
                scopeLabel: $ctx['ceS3Batch']->scope_label,
                reason: 'Same-day handover boundary check',
                scopeId: $ctx['ceS3Batch']->id,
            );
            expect($sameDay['assignment']->is_active)->toBeTrue();

            // Future-dated valid_from on outgoing assignment
            $sameDay['assignment']->update(['valid_from' => Carbon::now()->addDay()]);
            $future = $replaceAction->execute(
                assigner: $ceHod,
                targetUser: $staffC,
                targetRole: $tutorRole,
                scopeType: 'batch',
                scopeLabel: $ctx['ceS3Batch']->scope_label,
                reason: 'Future-dated handover boundary check',
                scopeId: $ctx['ceS3Batch']->id,
            );
            expect($future['assignment']->is_active)->toBeTrue();
        } finally {
            $this->tenantContext->forget();
        }
    });
});
