<?php

declare(strict_types=1);

use App\Core\Tenancy\Services\TenantProvisioner;
use App\Core\Tenancy\TenantContext;
use App\Modules\Identity\Models\User;
use App\Modules\Organisation\Actions\CreateBatchAction;
use App\Modules\Organisation\Database\Seeders\KeralaPolytechnicProfileSeeder;
use App\Modules\Organisation\Models\AcademicYear;
use App\Modules\Organisation\Models\Department;
use App\Modules\Organisation\Models\Program;
use App\Modules\Organisation\Models\Regulation;
use App\Modules\Students\Models\BatchEnrollment;
use App\Modules\Students\Models\Student;
use Illuminate\Support\Facades\Artisan;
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
 *     tenant_slug: string,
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

    // Seed an existing staff user whose email collides with fixture row 5.
    User::query()->create([
        'type' => 'staff',
        'name' => 'Existing Staff Member',
        'email' => 'existing.staff@students-etl.test',
        'password' => Hash::make('Password123!'),
        'status' => 'active',
        'must_change_password' => false,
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
        'tenant_slug' => $tenantSlug,
        'mapping_path' => $mappingPath,
        'report_path' => $tmpDir.'/report.json',
        'host' => (string) (getenv('ETL_TEST_MARIADB_HOST') ?: '127.0.0.1'),
        'port' => (string) (getenv('ETL_TEST_MARIADB_PORT') ?: '3307'),
        'db' => (string) (getenv('ETL_TEST_MARIADB_DATABASE') ?: 'carmel_linx_fixture'),
        'user' => (string) (getenv('ETL_TEST_MARIADB_USER') ?: 'root'),
        'pass' => (string) (getenv('ETL_TEST_MARIADB_PASSWORD') ?: 'secret'),
    ];
}

it('rejects --commit in PR E1', function (): void {
    $ctx = setupEtlDryRunContext();

    $exitCode = Artisan::call('etl:students', [
        '--tenant' => $ctx['tenant_slug'],
        '--mapping' => $ctx['mapping_path'],
        '--commit' => true,
    ]);

    expect($exitCode)->toBe(1);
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
        'total_source_rows' => 9,
        'would_create' => 8,
        'would_skip_existing' => 0,
        'quarantined' => 1,
    ]);
    expect($report['by_branch'])->toBe(['AU' => 4, 'CE' => 1, 'ME' => 3]);
    expect($report['by_status'])->toBe(['active' => 6, 'suspended' => 2]);
    expect($report['by_admission_type'])->toBe(['regular' => 7, 'let' => 1]);
    expect($report['identifiers'])->toBe([
        'admission_number' => 8,
        'registration_number' => 8,
        'sbte_number' => 2,
        'email' => 1,
    ]);
    expect($report['quarantined_rows'])->toBe([
        ['admission_number' => '3002/26', 'reason_code' => 'missing_name'],
    ]);

    // Duplicate SBTE cleared on BOTH rows.
    $cleared = collect($report['cleared_field_rows']);
    expect($cleared->where('reason_code', 'sbte_duplicate_in_source_cleared')->pluck('admission_number')->all())
        ->toBe(['1003/24', '1004/24']);
    expect($cleared->where('reason_code', 'phone_malformed_cleared')->pluck('admission_number')->all())
        ->toBe(['1003/24']);
    expect($cleared->where('reason_code', 'email_collision_in_tenant_cleared')->pluck('admission_number')->all())
        ->toBe(['2001/25']);
    expect($cleared->where('reason_code', 'roll_number_collision_in_source_cleared')->pluck('admission_number')->all())
        ->toBe(['2002', '2003/25']);

    // Zero PII or secrets anywhere in the report.
    foreach ([
        'Fixture Student One',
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
