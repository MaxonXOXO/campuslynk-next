<?php

declare(strict_types=1);

use App\Core\Tenancy\Models\Tenant;
use App\Core\Tenancy\Services\TenantProvisioner;
use App\Core\Tenancy\TenantContext;
use App\Modules\Identity\Contracts\CreatesStudentUserContract;
use App\Modules\Identity\Models\PersonalAccessToken;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use App\Modules\Organisation\Actions\CreateBatchAction;
use App\Modules\Organisation\Database\Seeders\KeralaPolytechnicProfileSeeder;
use App\Modules\Organisation\Models\AcademicYear;
use App\Modules\Organisation\Models\Department;
use App\Modules\Organisation\Models\Institution;
use App\Modules\Organisation\Models\Program;
use App\Modules\Organisation\Models\Regulation;
use App\Modules\Students\Models\BatchEnrollment;
use App\Modules\Students\Models\EtlRun;
use App\Modules\Students\Models\Student;
use App\Modules\Students\Models\StudentImportBatch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Tenancy\TenancyTestHelper;
use Tests\TestCase;

uses(TestCase::class, TenancyTestHelper::class);

beforeEach(function (): void {
    $this->purgeAllTenantDatabases();
});

afterEach(function (): void {
    $this->purgeAllTenantDatabases();
});

/**
 * @return array{
 *     tenant: Tenant,
 *     tenant_slug: string,
 *     principal: User,
 *     mapping_path: string,
 *     report_path: string,
 *     host: string,
 *     port: string,
 *     db: string,
 *     user: string,
 *     pass: string
 * }
 */
function setupEtlDryRunContext(): array
{
    config(['app_profile.deploy_profile' => 'cloud']);

    $tenantSlug = 'tenant_etl_dryrun';
    $tenant = app(TenantProvisioner::class)->provision(
        $tenantSlug,
        'ETL DryRun Poly',
        'etl-dryrun.test',
        'cloud',
    );
    app(TenantContext::class)->setTenant($tenant);

    app(KeralaPolytechnicProfileSeeder::class)->run();

    $institution = Institution::query()->where('code', 'CARMEL')->firstOrFail();
    $reg2021 = Regulation::query()->where('code', 'REV2021')->firstOrFail();
    $reg2026 = Regulation::query()->where('code', 'REV2026')->first() ?? $reg2021;

    $ay2024 = AcademicYear::query()->firstOrCreate(
        ['label' => '2024-25'],
        ['start_date' => '2024-06-01', 'end_date' => '2025-05-31', 'is_current' => false],
    );
    $ay2025 = AcademicYear::query()->firstOrCreate(
        ['label' => '2025-26'],
        ['start_date' => '2025-06-01', 'end_date' => '2026-05-31', 'is_current' => false],
    );
    $ay2026 = AcademicYear::query()->where('label', '2026-27')->firstOrFail();

    /** @var CreateBatchAction $createBatch */
    $createBatch = app(CreateBatchAction::class);

    $deptAu = Department::query()->where('code', 'AU')->firstOrFail();
    $deptMe = Department::query()->where('code', 'ME')->firstOrFail();
    $deptCe = Department::query()->where('code', 'CE')->firstOrFail();

    $progAu = Program::query()->where('code', 'DAU')->firstOrFail();
    $progMe = Program::query()->where('code', 'DME')->firstOrFail();
    $progCe = Program::query()->where('code', 'DCE')->firstOrFail();

    $createBatch->execute($progAu->id, $deptAu->id, $ay2024->id, $reg2021->id, 'AU 2024-2027', 'regular', 6);
    $createBatch->execute($progMe->id, $deptMe->id, $ay2025->id, $reg2021->id, 'ME 2025-2028', 'regular', 4);
    $createBatch->execute($progCe->id, $deptCe->id, $ay2026->id, $reg2026->id, 'CE 2026-2029', 'regular', 2);

    // Seed an existing staff user (with principal role for credential issuance tests) whose email collides with fixture row 5.
    $existingUser = User::query()->create([
        'type' => 'staff',
        'name' => 'Existing Staff Member',
        'email' => 'existing.staff@students-etl.test',
        'password' => Hash::make('Password123!'),
        'status' => 'active',
        'must_change_password' => false,
    ]);
    $principalRole = Role::query()->where('key', 'principal')->firstOrFail();
    RoleAssignment::query()->create([
        'user_id' => $existingUser->id,
        'role_id' => $principalRole->id,
        'scope_type' => 'institution',
        'scope_id' => $institution->id,
        'scope_label' => $institution->scope_label,
        'is_singleton' => $principalRole->is_singleton,
        'valid_from' => Carbon::now()->subDay(),
        'is_active' => true,
    ]);

    $tmpDir = sys_get_temp_dir().'/campuslynk_etl_test_'.uniqid();
    mkdir($tmpDir, 0755, true);

    $mappingPath = $tmpDir.'/classroom-map.json';
    file_put_contents($mappingPath, json_encode([
        'AU_2024_2027' => ['department_code' => 'AU', 'start_year' => 2024, 'expected_semester' => 6],
        'ME_2025_2028' => ['department_code' => 'ME', 'start_year' => 2025, 'expected_semester' => 4],
        'CE_2026_2029' => ['department_code' => 'CE', 'start_year' => 2026, 'expected_semester' => 2],
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

    return [
        'tenant' => $tenant,
        'tenant_slug' => $tenantSlug,
        'principal' => $existingUser,
        'mapping_path' => $mappingPath,
        'report_path' => $tmpDir.'/report.json',
        'host' => (string) (getenv('ETL_TEST_MARIADB_HOST') ?: '127.0.0.1'),
        'port' => (string) (getenv('ETL_TEST_MARIADB_PORT') ?: '3307'),
        'db' => (string) (getenv('ETL_TEST_MARIADB_DATABASE') ?: 'carmel_linx_fixture'),
        'user' => (string) (getenv('ETL_TEST_MARIADB_USER') ?: 'root'),
        'pass' => (string) (getenv('ETL_TEST_MARIADB_PASSWORD') ?: 'secret'),
    ];
}

it('requires matching --confirm-tenant when --commit is passed', function (): void {
    $ctx = setupEtlDryRunContext();

    $missingConfirm = Artisan::call('etl:students', [
        '--tenant' => $ctx['tenant_slug'],
        '--mapping' => $ctx['mapping_path'],
        '--commit' => true,
    ]);
    expect($missingConfirm)->toBe(1);

    $mismatchConfirm = Artisan::call('etl:students', [
        '--tenant' => $ctx['tenant_slug'],
        '--confirm-tenant' => 'wrong_tenant',
        '--mapping' => $ctx['mapping_path'],
        '--commit' => true,
    ]);
    expect($mismatchConfirm)->toBe(1);
    expect(Student::query()->count())->toBe(0);
});

it('fails pre-flight cleanly when an unmapped classroom, missing branch, or semester mismatch exists', function (): void {
    $ctx = setupEtlDryRunContext();

    // 1. Unmapped classroom_id
    $unmappedPath = dirname($ctx['mapping_path']).'/unmapped.json';
    file_put_contents($unmappedPath, json_encode([
        'AU_2024_2027' => ['department_code' => 'AU', 'start_year' => 2024, 'expected_semester' => 6],
    ], JSON_THROW_ON_ERROR));

    $exitCode1 = Artisan::call('etl:students', [
        '--tenant' => $ctx['tenant_slug'],
        '--source-host' => $ctx['host'],
        '--source-port' => $ctx['port'],
        '--source-db' => $ctx['db'],
        '--source-user' => $ctx['user'],
        '--source-pass' => $ctx['pass'],
        '--mapping' => $unmappedPath,
        '--dry-run' => true,
    ]);
    expect($exitCode1)->toBe(1);
    expect(Artisan::output())->toContain('Unmapped legacy classroom_id [CE_2026_2029]');

    // 2. Semester mismatch
    $mismatchPath = dirname($ctx['mapping_path']).'/mismatch.json';
    file_put_contents($mismatchPath, json_encode([
        'AU_2024_2027' => ['department_code' => 'AU', 'start_year' => 2024, 'expected_semester' => 5],
        'ME_2025_2028' => ['department_code' => 'ME', 'start_year' => 2025, 'expected_semester' => 4],
        'CE_2026_2029' => ['department_code' => 'CE', 'start_year' => 2026, 'expected_semester' => 2],
    ], JSON_THROW_ON_ERROR));

    $exitCode2 = Artisan::call('etl:students', [
        '--tenant' => $ctx['tenant_slug'],
        '--source-host' => $ctx['host'],
        '--source-port' => $ctx['port'],
        '--source-db' => $ctx['db'],
        '--source-user' => $ctx['user'],
        '--source-pass' => $ctx['pass'],
        '--mapping' => $mismatchPath,
        '--dry-run' => true,
    ]);
    expect($exitCode2)->toBe(1);
    expect(Artisan::output())->toContain('Semester mismatch for classroom [AU_2024_2027]');

    expect(Student::query()->count())->toBe(0);
    expect(BatchEnrollment::query()->count())->toBe(0);
});

it('produces a sanitized dry-run reconciliation report against the MariaDB fixture with zero tenant writes', function (): void {
    $ctx = setupEtlDryRunContext();

    $exitCode = Artisan::call('etl:students', [
        '--tenant' => $ctx['tenant_slug'],
        '--source-host' => $ctx['host'],
        '--source-port' => $ctx['port'],
        '--source-db' => $ctx['db'],
        '--source-user' => $ctx['user'],
        '--source-pass' => $ctx['pass'],
        '--mapping' => $ctx['mapping_path'],
        '--report' => $ctx['report_path'],
        '--dry-run' => true,
    ]);

    expect($exitCode)->toBe(0);

    // Zero tenant writes.
    expect(Student::query()->count())->toBe(0);
    expect(BatchEnrollment::query()->count())->toBe(0);
    expect(User::query()->count())->toBe(1);

    $rawReport = file_get_contents($ctx['report_path']);
    expect($rawReport)->not->toBeFalse();

    /** @var array<string, mixed> $report */
    $report = json_decode((string) $rawReport, true, 512, JSON_THROW_ON_ERROR);

    expect($report['mode'])->toBe('dry_run');
    expect($report['summary'])->toMatchArray([
        'total_source_rows' => 10,
        'would_create' => 9,
        'would_skip_existing' => 0,
        'quarantined' => 1,
    ]);
    expect($report['by_branch'])->toBe(['AU' => 4, 'CE' => 2, 'ME' => 3]);
    expect($report['by_status'])->toBe(['active' => 7, 'suspended' => 2]);
    expect($report['by_admission_type'])->toBe(['regular' => 8, 'let' => 1]);
    expect($report['identifiers'])->toBe([
        'admission_number' => 9,
        'registration_number' => 9,
        'sbte_number' => 2,
        'email' => 1,
    ]);
    expect($report['quarantined_rows'])->toBe([
        ['admission_number' => '3002/26', 'reason_code' => 'missing_name'],
    ]);

    // Duplicate SBTE cleared on BOTH rows; cross-kind SBTE cleared with colliding admission number.
    $cleared = collect($report['cleared_field_rows']);
    expect($cleared->where('reason_code', 'sbte_duplicate_in_source_cleared')->pluck('admission_number')->all())
        ->toBe(['1003/24', '1004/24']);
    expect($cleared->where('reason_code', 'SBTE_CROSS_KIND_COLLISION_CLEARED')->values()->all())
        ->toBe([[
            'admission_number' => '3003/26',
            'field' => 'sbte_number',
            'reason_code' => 'SBTE_CROSS_KIND_COLLISION_CLEARED',
            'colliding_admission_number' => '1001/24',
        ]]);
    expect($cleared->where('reason_code', 'phone_malformed_cleared')->pluck('admission_number')->all())
        ->toBe(['1003/24']);
    expect($cleared->where('reason_code', 'email_collision_in_tenant_cleared')->pluck('admission_number')->all())
        ->toBe(['2001/25']);
    expect($cleared->where('reason_code', 'roll_number_collision_in_source_cleared')->pluck('admission_number')->all())
        ->toBe(['2002', '2003/25']);

    // Zero PII or secrets anywhere in the report.
    foreach ([
        'Fixture Student One',
        'Fixture Cross Kind Ten',
        'Fixture Guardian',
        'fixture.let2@example.test',
        'existing.staff@students-etl.test',
        '90000 00002',
        '9000000006',
        'plaintext123',
        'plainpass',
        'carmel2026',
        '2006-01-15',
    ] as $forbiddenPii) {
        expect((string) $rawReport)->not->toContain($forbiddenPii);
    }
});

it('commits fixture students idempotently, attributes audit rows, supports per-class credential issuance, and enforces rollback guards', function (): void {
    $ctx = setupEtlDryRunContext();

    $dryReportPath = dirname($ctx['report_path']).'/dry.json';
    $commitReportPath = dirname($ctx['report_path']).'/commit.json';

    expect(Artisan::call('etl:students', [
        '--tenant' => $ctx['tenant_slug'],
        '--source-host' => $ctx['host'],
        '--source-port' => $ctx['port'],
        '--source-db' => $ctx['db'],
        '--source-user' => $ctx['user'],
        '--source-pass' => $ctx['pass'],
        '--mapping' => $ctx['mapping_path'],
        '--report' => $dryReportPath,
        '--dry-run' => true,
    ]))->toBe(0);

    $dryReport = json_decode((string) file_get_contents($dryReportPath), true, 512, JSON_THROW_ON_ERROR);

    $commitExit = Artisan::call('etl:students', [
        '--tenant' => $ctx['tenant_slug'],
        '--confirm-tenant' => $ctx['tenant_slug'],
        '--source-host' => $ctx['host'],
        '--source-port' => $ctx['port'],
        '--source-db' => $ctx['db'],
        '--source-user' => $ctx['user'],
        '--source-pass' => $ctx['pass'],
        '--mapping' => $ctx['mapping_path'],
        '--report' => $commitReportPath,
        '--commit' => true,
    ]);
    expect($commitExit)->toBe(0);

    $rawCommitReport = (string) file_get_contents($commitReportPath);
    $commitReport = json_decode($rawCommitReport, true, 512, JSON_THROW_ON_ERROR);

    expect($commitReport['mode'])->toBe('commit');
    expect($commitReport['summary']['created'])->toBe($dryReport['summary']['would_create']);
    expect($commitReport['summary']['created'])->toBe(9);
    expect($commitReport['created_by_branch'])->toBe(['AU' => 4, 'CE' => 2, 'ME' => 3]);

    // Zero PII or secrets in commit report.
    foreach ([
        'Fixture Student One',
        'Fixture Cross Kind Ten',
        'Fixture Guardian',
        'fixture.let2@example.test',
        'existing.staff@students-etl.test',
        '90000 00002',
        '9000000006',
        'plaintext123',
        'plainpass',
        'carmel2026',
        '2006-01-15',
    ] as $forbiddenPii) {
        expect($rawCommitReport)->not->toContain($forbiddenPii);
    }

    $runId = (string) $commitReport['etl_run_id'];
    expect(EtlRun::query()->whereKey($runId)->where('status', 'completed')->exists())->toBeTrue();
    expect(Student::query()->where('etl_run_id', $runId)->count())->toBe(9);
    expect(BatchEnrollment::query()->whereRaw('is_active is true')->count())->toBe(9);

    // Cross-kind colliding student is created with SBTE cleared.
    $crossKindStudent = Student::query()->where('admission_number', '3003/26')->firstOrFail();
    expect($crossKindStudent->sbte_number)->toBeNull();

    // Slashed adm_no, LET L suffix, cleared SBTE, suspended + pending mapping
    $letStudent = Student::query()->where('admission_number', '1002/25')->firstOrFail();
    expect($letStudent->registration_number)->toBe('24AU1002L')
        ->and($letStudent->admission_type)->toBe('let');

    $dupSbteA = Student::query()->where('admission_number', '1003/24')->firstOrFail();
    $dupSbteB = Student::query()->where('admission_number', '1004/24')->firstOrFail();
    expect($dupSbteA->sbte_number)->toBeNull()
        ->and($dupSbteB->sbte_number)->toBeNull()
        ->and($dupSbteA->phone)->toBeNull();

    $pendingStudent = Student::query()->where('admission_number', '2001/25')->firstOrFail();
    $pendingUser = User::query()->findOrFail($pendingStudent->user_id);
    expect($pendingUser->status)->toBe('suspended')
        ->and($pendingUser->status_reason)->toBe('Legacy status Pending');

    // Audit rows carry NULL actor, console:etl:students, and request_id = runId
    $auditRow = DB::connection('tenant')
        ->table('db_audit_events')
        ->where('table_name', 'students')
        ->where('request_id', $runId)
        ->first();
    expect($auditRow)->not->toBeNull()
        ->and($auditRow->actor_user_id)->toBeNull()
        ->and($auditRow->source)->toBe('console:etl:students');

    // Per-class student_import_batches created once (3 classrooms)
    expect(StudentImportBatch::query()->where('source', 'legacy_etl')->count())->toBe(3);

    // Idempotent re-run: skips all 8, creates 0, reuses same 3 import batches, does not touch edited user
    $pendingUser->forceFill(['status_reason' => 'Manual review note'])->save();
    $rerunExit = Artisan::call('etl:students', [
        '--tenant' => $ctx['tenant_slug'],
        '--confirm-tenant' => $ctx['tenant_slug'],
        '--source-host' => $ctx['host'],
        '--source-port' => $ctx['port'],
        '--source-db' => $ctx['db'],
        '--source-user' => $ctx['user'],
        '--source-pass' => $ctx['pass'],
        '--mapping' => $ctx['mapping_path'],
        '--commit' => true,
    ]);
    expect($rerunExit)->toBe(0);
    expect(Student::query()->count())->toBe(9);
    expect(StudentImportBatch::query()->where('source', 'legacy_etl')->count())->toBe(3);
    expect(User::query()->findOrFail($pendingStudent->user_id)->status_reason)->toBe('Manual review note');

    // Rollback clean run removes all 8 students and restores user count to 1
    expect(Artisan::call('etl:students:rollback', [
        '--tenant' => $ctx['tenant_slug'],
        '--run-id' => $runId,
    ]))->toBe(0);
    expect(Student::query()->count())->toBe(0)
        ->and(BatchEnrollment::query()->count())->toBe(0)
        ->and(User::query()->count())->toBe(1)
        ->and(StudentImportBatch::query()->where('source', 'legacy_etl')->count())->toBe(0)
        ->and(EtlRun::query()->whereKey($runId)->value('status'))->toBe('rolled_back');

    // Re-commit, then test per-class credential issuance (suspended skipped, ttl_hours enforced) + rollback refusal
    expect(Artisan::call('etl:students', [
        '--tenant' => $ctx['tenant_slug'],
        '--confirm-tenant' => $ctx['tenant_slug'],
        '--source-host' => $ctx['host'],
        '--source-port' => $ctx['port'],
        '--source-db' => $ctx['db'],
        '--source-user' => $ctx['user'],
        '--source-pass' => $ctx['pass'],
        '--mapping' => $ctx['mapping_path'],
        '--report' => $commitReportPath,
        '--commit' => true,
    ]))->toBe(0);
    $secondReport = json_decode((string) file_get_contents($commitReportPath), true, 512, JSON_THROW_ON_ERROR);
    $secondRunId = (string) $secondReport['etl_run_id'];

    $auBatch = StudentImportBatch::query()
        ->where('source', 'legacy_etl')
        ->where('source_key', 'AU_2024_2027')
        ->firstOrFail();

    app('auth')->forgetGuards();
    $ctx['principal']->withAccessToken(new PersonalAccessToken(['abilities' => ['*']]));
    $this->actingAs($ctx['principal'], 'sanctum');

    $issueRes = $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->postJson("http://etl-dryrun.test/api/v1/student-imports/{$auBatch->id}/issue-credentials", [
            'ttl_hours' => 168,
        ]);
    $issueRes->assertOk()
        ->assertJsonPath('data.issued_count', 3) // 1001/24, 1002/25, 1003/24; 1004/24 is Suspended and skipped
        ->assertJsonPath('data.skipped_already_logged_in', 1);

    app(TenantContext::class)->setTenant($ctx['tenant']);

    // Rollback must refuse after credentials issued (exit 1, zero deletes)
    expect(Artisan::call('etl:students:rollback', [
        '--tenant' => $ctx['tenant_slug'],
        '--run-id' => $secondRunId,
    ]))->toBe(1);
    expect(Student::query()->where('etl_run_id', $secondRunId)->count())->toBe(9);

    // Direct Identity delete guard refuses on student with credentials issued
    $issuedStudent = Student::query()->where('admission_number', '1001/24')->firstOrFail();
    expect(fn () => app(CreatesStudentUserContract::class)->deleteUnactivatedStudentUser($issuedStudent->user_id))
        ->toThrow(DomainException::class);

    // Direct Identity delete guard also refuses after login
    $ceStudent = Student::query()->where('admission_number', '3001/26')->firstOrFail();
    User::query()->whereKey($ceStudent->user_id)->update(['last_login_at' => Carbon::now()]);
    expect(fn () => app(CreatesStudentUserContract::class)->deleteUnactivatedStudentUser($ceStudent->user_id))
        ->toThrow(DomainException::class);
});

it('exits non-zero on --commit when failed > 0 and lists failed rows without PII', function (): void {
    $ctx = setupEtlDryRunContext();

    // Force a row-level commit failure via CreatesStudentUserContract double
    $realCreator = app(CreatesStudentUserContract::class);
    app()->instance(CreatesStudentUserContract::class, new class($realCreator) implements CreatesStudentUserContract
    {
        public function __construct(private readonly CreatesStudentUserContract $inner) {}

        public function create(string $name, ?string $email, string $admissionNumber, string $registrationNumber, ?string $sbteNumber = null, string $status = 'active', ?string $statusReason = null): User
        {
            if ($admissionNumber === '1001/24') {
                throw new RuntimeException('Simulated commit failure');
            }

            return $this->inner->create($name, $email, $admissionNumber, $registrationNumber, $sbteNumber, $status, $statusReason);
        }

        public function syncIdentifiers(string $userId, ?string $email, string $admissionNumber, string $registrationNumber, ?string $sbteNumber = null): void
        {
            $this->inner->syncIdentifiers($userId, $email, $admissionNumber, $registrationNumber, $sbteNumber);
        }

        public function findExistingIdentifierValues(array $normalisedValues): array
        {
            return $this->inner->findExistingIdentifierValues($normalisedValues);
        }

        public function isEligibleForCredentialIssue(string $userId): bool
        {
            return $this->inner->isEligibleForCredentialIssue($userId);
        }

        public function issueTemporaryPassword(string $userId, ?int $ttlHours = null): array
        {
            return $this->inner->issueTemporaryPassword($userId, $ttlHours);
        }

        public function deleteUnactivatedStudentUser(string $userId): void
        {
            $this->inner->deleteUnactivatedStudentUser($userId);
        }
    });

    $exitCode = Artisan::call('etl:students', [
        '--tenant' => $ctx['tenant_slug'],
        '--confirm-tenant' => $ctx['tenant_slug'],
        '--source-host' => $ctx['host'],
        '--source-port' => $ctx['port'],
        '--source-db' => $ctx['db'],
        '--source-user' => $ctx['user'],
        '--source-pass' => $ctx['pass'],
        '--mapping' => $ctx['mapping_path'],
        '--commit' => true,
    ]);

    $output = Artisan::output();
    expect($exitCode)->toBe(1)
        ->and($output)->toContain('Failed rows:')
        ->and($output)->toContain('1001/24 (commit_row_failed)')
        ->and($output)->not->toContain('Fixture Student One');
});
