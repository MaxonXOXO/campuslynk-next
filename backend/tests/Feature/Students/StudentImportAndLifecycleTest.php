<?php

declare(strict_types=1);

use App\Core\Audit\Savepoint;
use App\Core\Tenancy\Services\TenantProvisioner;
use App\Core\Tenancy\TenantContext;
use App\Modules\Identity\Contracts\CreatesStudentUserContract;
use App\Modules\Identity\Models\PersonalAccessToken;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserIdentifier;
use App\Modules\Organisation\Actions\CreateBatchAction;
use App\Modules\Organisation\Database\Seeders\KeralaPolytechnicProfileSeeder;
use App\Modules\Organisation\Models\AcademicYear;
use App\Modules\Organisation\Models\Department;
use App\Modules\Organisation\Models\Institution;
use App\Modules\Organisation\Models\Program;
use App\Modules\Organisation\Models\Regulation;
use App\Modules\Students\Jobs\CommitStudentImportJob;
use App\Modules\Students\Models\Student;
use App\Modules\Students\Models\StudentImportBatch;
use App\Modules\Students\Models\StudentImportRow;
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

/**
 * @return array<string, mixed>
 */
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

    app(KeralaPolytechnicProfileSeeder::class)->run();

    $institution = Institution::query()->where('code', 'CARMEL')->firstOrFail();
    $deptAu = Department::query()->where('code', 'AU')->firstOrFail();
    $deptMe = Department::query()->where('code', 'ME')->firstOrFail();
    $progAu = Program::query()->where('code', 'DAU')->firstOrFail();
    $progMe = Program::query()->where('code', 'DME')->firstOrFail();
    $acadYear = AcademicYear::query()->where('label', '2026-27')->firstOrFail();
    $reg2021 = Regulation::query()->where('code', 'REV2021')->firstOrFail();

    /** @var CreateBatchAction $createBatch */
    $createBatch = app(CreateBatchAction::class);
    $batchAu = $createBatch->execute($progAu->id, $deptAu->id, $acadYear->id, $reg2021->id, 'AU 2026-2029', 'regular', 4);
    $batchMe = $createBatch->execute($progMe->id, $deptMe->id, $acadYear->id, $reg2021->id, 'ME 2026-2029', 'regular', 4);

    $createActor = function (string $name, string $roleKey, string $scopeType, $scopeModel): User {
        $u = User::query()->create([
            'type' => 'staff',
            'name' => $name,
            'email' => strtolower(str_replace(' ', '.', $name)).'@students-pr1.test',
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
        ->post('http://students-pr1.test/api/v1/student-imports/preview', [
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
    ])->postJson("http://students-pr1.test/api/v1/student-imports/{$importBatchId}/commit");

    $commit1->assertStatus(202);
    Queue::assertPushed(CommitStudentImportJob::class, 1);

    $commit2 = $this->withHeaders([
        'X-Tenant' => $ctx['tenant']->slug,
        'Idempotency-Key' => 'idem-student-commit-1',
    ])->postJson("http://students-pr1.test/api/v1/student-imports/{$importBatchId}/commit");

    $commit2->assertStatus(202);
    Queue::assertPushed(CommitStudentImportJob::class, 1);

    app(TenantContext::class)->setTenant($ctx['tenant']);
    $job = new CommitStudentImportJob($importBatchId, $principal->id);
    app()->call([$job, 'handle']);

    $importBatch = StudentImportBatch::query()->findOrFail($importBatchId);
    expect($importBatch->status)->toBe('completed');
    expect($importBatch->created_count)->toBe(2);

    $arjun = Student::query()->where('admission_number', '3966/23')->firstOrFail();
    expect($arjun->registration_number)->toBe('26AU3966');
    expect($arjun->phone)->toBe('7560856757');
    expect(UserIdentifier::query()->where('user_id', $arjun->user_id)->where('kind', 'mobile')->exists())->toBeFalse();

    $meera = Student::query()->where('admission_number', '4288/25')->firstOrFail();
    expect($meera->registration_number)->toBe('26AU4288L');
    expect($meera->admission_year)->toBe(2027);
    expect($meera->phone)->toBeNull();
    expect($meera->activeEnrollment?->batch_id)->toBe($batchAu->id);

    $issueRes = $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->postJson("http://students-pr1.test/api/v1/student-imports/{$importBatchId}/issue-credentials");

    $issueRes->assertOk();
    expect($issueRes->json('data.issued_count'))->toBe(2);
    expect($issueRes->json('data.is_partial'))->toBeFalse();
    $creds = $issueRes->json('data.credentials');
    expect($creds)->toHaveCount(2);
    $arjunCred = collect($creds)->firstWhere('admission_number', '3966/23');
    expect($arjunCred['temporary_password'])->not->toBeEmpty();

    app(TenantContext::class)->setTenant($ctx['tenant']);
    $issuedBatch = StudentImportBatch::query()->findOrFail($importBatchId);
    expect($issuedBatch->credentials_issued_at)->not->toBeNull();
    expect($issuedBatch->credentials_issued_by_user_id)->toBe($principal->id);
    expect($issuedBatch->credentials_issuing_at)->toBeNull();

    $arjunHashBefore = User::query()->findOrFail($arjun->user_id)->password;
    $meeraHashBefore = User::query()->findOrFail($meera->user_id)->password;

    // Second sequential call without reissue returns 409 and rotates no passwords
    $secondCall = $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->postJson("http://students-pr1.test/api/v1/student-imports/{$importBatchId}/issue-credentials");
    $secondCall->assertStatus(409);
    expect(json_encode($secondCall->json()))->not->toContain($arjunCred['temporary_password']);

    app(TenantContext::class)->setTenant($ctx['tenant']);
    expect(User::query()->findOrFail($arjun->user_id)->password)->toBe($arjunHashBefore);
    expect(User::query()->findOrFail($meera->user_id)->password)->toBe($meeraHashBefore);

    $auditDump = json_encode(DB::connection('tenant')->table('activity_log')->get());
    expect($auditDump)->not->toContain($arjunCred['temporary_password']);

    // Mark Arjun as logged in -> explicit reissue skips Arjun and rotates only Meera
    User::query()->whereKey($arjun->user_id)->update(['last_login_at' => now()]);
    $reissueRes = $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->postJson("http://students-pr1.test/api/v1/student-imports/{$importBatchId}/issue-credentials", [
            'reissue' => true,
        ]);
    $reissueRes->assertOk();
    expect($reissueRes->json('data.issued_count'))->toBe(1);
    expect($reissueRes->json('data.skipped_already_logged_in'))->toBe(1);

    app(TenantContext::class)->setTenant($ctx['tenant']);
    expect(User::query()->findOrFail($arjun->user_id)->password)->toBe($arjunHashBefore);
    expect(User::query()->findOrFail($meera->user_id)->password)->not->toBe($meeraHashBefore);
});

it('handles concurrent/stale claims, partial-failure retry without re-rotating succeeded rows, and single-student reset 409', function (): void {
    $ctx = seedStudentsTestContext();
    $batchAu = $ctx['batchAu'];
    $principal = $ctx['principal'];

    actAsStudentActor($principal);

    $csv = implode("\n", [
        'admission_number,name,admission_type',
        '6001/24,First Student,Regular',
        '6002/24,Second Student,Regular',
    ]);

    $previewRes = $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->post('http://students-pr1.test/api/v1/student-imports/preview', [
            'batch_id' => $batchAu->id,
            'file' => UploadedFile::fake()->createWithContent('two.csv', $csv),
        ])
        ->assertCreated();

    $importBatchId = $previewRes->json('data.batch.id');

    $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->postJson("http://students-pr1.test/api/v1/student-imports/{$importBatchId}/commit")
        ->assertStatus(202);

    app(TenantContext::class)->setTenant($ctx['tenant']);
    $first = Student::query()->where('admission_number', '6001/24')->firstOrFail();
    $second = Student::query()->where('admission_number', '6002/24')->firstOrFail();

    // Active claim blocks concurrent call with 409
    StudentImportBatch::query()->whereKey($importBatchId)->update([
        'credentials_issuing_at' => now(),
    ]);
    $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->postJson("http://students-pr1.test/api/v1/student-imports/{$importBatchId}/issue-credentials")
        ->assertStatus(409);

    // Stale claim (> 5 min) is taken over under FOR UPDATE; simulate partial failure on second student
    app(TenantContext::class)->setTenant($ctx['tenant']);
    StudentImportBatch::query()->whereKey($importBatchId)->update([
        'credentials_issuing_at' => now()->subMinutes(6),
    ]);

    $realCreator = app(CreatesStudentUserContract::class);
    $secondUserId = $second->user_id;
    app()->instance(CreatesStudentUserContract::class, new class($realCreator, $secondUserId) implements CreatesStudentUserContract
    {
        public function __construct(
            private readonly CreatesStudentUserContract $inner,
            private readonly string $failUserId,
        ) {}

        public function create(string $name, ?string $email, string $admissionNumber, string $registrationNumber, ?string $sbteNumber = null, string $status = 'active', ?string $statusReason = null): User
        {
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
            if ($userId === $this->failUserId) {
                throw new RuntimeException('Simulated failure on second student.');
            }

            return $this->inner->issueTemporaryPassword($userId, $ttlHours);
        }

        public function deleteUnactivatedStudentUser(string $userId): void
        {
            $this->inner->deleteUnactivatedStudentUser($userId);
        }
    });

    $partialRes = $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->postJson("http://students-pr1.test/api/v1/student-imports/{$importBatchId}/issue-credentials");
    $partialRes->assertOk();
    expect($partialRes->json('data.is_partial'))->toBeTrue();
    expect($partialRes->json('data.issued_count'))->toBe(1);
    expect($partialRes->json('data.failed_count'))->toBe(1);
    expect($partialRes->json('data.failed_students.0.student_id'))->toBe($second->id);

    app(TenantContext::class)->setTenant($ctx['tenant']);
    $batchAfterPartial = StudentImportBatch::query()->findOrFail($importBatchId);
    expect($batchAfterPartial->credentials_issued_at)->toBeNull();
    expect($batchAfterPartial->credentials_issuing_at)->toBeNull();
    expect(StudentImportRow::query()->where('created_student_id', $first->id)->value('credentials_issued_at'))->not->toBeNull();
    expect(StudentImportRow::query()->where('created_student_id', $second->id)->value('credentials_issued_at'))->toBeNull();

    $firstHashAfterPartial = User::query()->findOrFail($first->user_id)->password;

    // Restore real service and retry WITHOUT reissue=true -> rotates ONLY second student
    app()->instance(CreatesStudentUserContract::class, $realCreator);
    $retryRes = $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->postJson("http://students-pr1.test/api/v1/student-imports/{$importBatchId}/issue-credentials");
    $retryRes->assertOk();
    expect($retryRes->json('data.is_partial'))->toBeFalse();
    expect($retryRes->json('data.issued_count'))->toBe(1);
    expect($retryRes->json('data.credentials.0.student_id'))->toBe($second->id);

    app(TenantContext::class)->setTenant($ctx['tenant']);
    expect(User::query()->findOrFail($first->user_id)->password)->toBe($firstHashAfterPartial);
    expect(StudentImportBatch::query()->findOrFail($importBatchId)->credentials_issued_at)->not->toBeNull();

    // Single-student reset-credentials refuses a student who has logged in with 409
    User::query()->whereKey($first->user_id)->update(['last_login_at' => now()]);
    $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->postJson("http://students-pr1.test/api/v1/students/{$first->id}/reset-credentials")
        ->assertStatus(409);
});

it('enforces permission scoping for HOD and Tutor and keeps student identifiers consistent on update', function (): void {
    $ctx = seedStudentsTestContext();

    actAsStudentActor($ctx['hodAu']);
    $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->postJson('http://students-pr1.test/api/v1/students', [
            'batch_id' => $ctx['batchMe']->id,
            'name' => 'Wrong Dept Student',
            'admission_number' => '5001/24',
        ])
        ->assertForbidden();

    actAsStudentActor($ctx['tutorAu']);
    $createRes = $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->postJson('http://students-pr1.test/api/v1/students', [
            'batch_id' => $ctx['batchAu']->id,
            'name' => 'Direct Student',
            'admission_number' => '5002/24',
            'sbte_number' => 'SBTE5002',
        ]);
    $createRes->assertCreated();
    $studentId = $createRes->json('data.id');

    $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->patchJson("http://students-pr1.test/api/v1/students/{$studentId}", [
            'sbte_number' => 'SBTE5002-REV',
        ])
        ->assertOk();

    app(TenantContext::class)->setTenant($ctx['tenant']);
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
                'admission_year' => 2026,
                'admission_type' => 'regular',
            ]);
        });
        expect($failed)->toBeNull();

        return (string) DB::connection('tenant')->table('students')->where('id', $student->id)->value('admission_number');
    });
    expect($afterFailure)->toBe('5002/24');
});

it('enforces ttl_hours bounds (24 to 336) and audits custom ttl on issue-credentials', function (): void {
    $ctx = seedStudentsTestContext();
    actAsStudentActor($ctx['principal']);

    $csv = implode("\n", [
        'admission_number,name,admission_type,admission_year,registration_number,roll_number,sbte_number,email,phone,date_of_birth,date_of_joining,gender,quota,guardian_name,guardian_relationship,guardian_mobile',
        '7001/26,TTL Student,Regular,, ,1,,,,2008-01-01,2026-07-01,Female,GN,,,',
    ]);
    $file = UploadedFile::fake()->createWithContent('ttl.csv', $csv);

    $preview = $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->post('http://students-pr1.test/api/v1/student-imports/preview', [
            'batch_id' => $ctx['batchAu']->id,
            'file' => $file,
        ]);
    $preview->assertCreated();
    $importId = (string) $preview->json('data.batch.id');

    $this->withHeaders([
        'X-Tenant' => $ctx['tenant']->slug,
        'Idempotency-Key' => 'idem-ttl-test',
    ])->postJson("http://students-pr1.test/api/v1/student-imports/{$importId}/commit")
        ->assertAccepted();

    app(TenantContext::class)->setTenant($ctx['tenant']);

    // Out-of-bounds TTL rejected with 422
    $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->postJson("http://students-pr1.test/api/v1/student-imports/{$importId}/issue-credentials", ['ttl_hours' => 23])
        ->assertUnprocessable();
    $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->postJson("http://students-pr1.test/api/v1/student-imports/{$importId}/issue-credentials", ['ttl_hours' => 337])
        ->assertUnprocessable();

    // Valid custom TTL (168h = 7 days)
    $issued = $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->postJson("http://students-pr1.test/api/v1/student-imports/{$importId}/issue-credentials", ['ttl_hours' => 168]);
    $issued->assertOk()
        ->assertJsonPath('data.issued_count', 1);

    $expiresAt = Carbon::parse((string) $issued->json('data.credentials.0.expires_at'));
    expect(now()->diffInHours($expiresAt))->toBeGreaterThanOrEqual(167)
        ->and(now()->diffInHours($expiresAt))->toBeLessThanOrEqual(169);

    app(TenantContext::class)->setTenant($ctx['tenant']);

    $activityProps = DB::connection('tenant')
        ->table('activity_log')
        ->where('event', 'student_credentials.batch_issued')
        ->orderByDesc('id')
        ->value('properties');
    expect(json_decode((string) $activityProps, true, 512, JSON_THROW_ON_ERROR)['ttl_hours'] ?? null)->toBe(168);
});

it('lists existing import batches for a batch including legacy_etl batches and enforces scope', function (): void {
    $ctx = seedStudentsTestContext();
    actAsStudentActor($ctx['principal']);

    app(TenantContext::class)->setTenant($ctx['tenant']);
    $legacyBatch = StudentImportBatch::query()->create([
        'uploaded_by_user_id' => null,
        'batch_id' => $ctx['batchAu']->id,
        'source' => 'legacy_etl',
        'source_key' => 'AU_2026_2029',
        'filename' => 'legacy_etl_AU_2026_2029.sql',
        'file_hash' => hash('sha256', 'AU_2026_2029'),
        'status' => 'completed',
        'total_rows' => 55,
        'valid_rows' => 55,
        'created_count' => 55,
    ]);

    $res = $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->getJson("http://students-pr1.test/api/v1/student-imports?batch_id={$ctx['batchAu']->id}");

    $res->assertOk()
        ->assertJsonPath('data.0.id', $legacyBatch->id)
        ->assertJsonPath('data.0.source', 'legacy_etl')
        ->assertJsonPath('data.0.uploaded_by_user_id', null)
        ->assertJsonPath('data.0.credentials_status', 'not_issued');

    // Out-of-scope HOD (AU HOD cannot list ME batch imports)
    actAsStudentActor($ctx['hodAu']);
    $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->getJson("http://students-pr1.test/api/v1/student-imports?batch_id={$ctx['batchMe']->id}")
        ->assertForbidden();
});

it('pins the exact response keys of POST /student-imports/{id}/issue-credentials', function (): void {
    $ctx = seedStudentsTestContext();
    actAsStudentActor($ctx['principal']);

    $csv = implode("\n", [
        'admission_number,name,admission_type,admission_year,registration_number,roll_number,sbte_number,email,phone,date_of_birth,date_of_joining,gender,quota,guardian_name,guardian_relationship,guardian_mobile',
        '8001/26,Pin Shape Student,Regular,, ,1,,,,2008-01-01,2026-07-01,Female,GN,,,',
    ]);
    $file = UploadedFile::fake()->createWithContent('pin.csv', $csv);

    $preview = $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->post('http://students-pr1.test/api/v1/student-imports/preview', [
            'batch_id' => $ctx['batchAu']->id,
            'file' => $file,
        ]);
    $preview->assertCreated();
    $importId = (string) $preview->json('data.batch.id');

    $this->withHeaders([
        'X-Tenant' => $ctx['tenant']->slug,
        'Idempotency-Key' => 'idem-pin-shape',
    ])->postJson("http://students-pr1.test/api/v1/student-imports/{$importId}/commit")
        ->assertAccepted();

    $res = $this->withHeaders(['X-Tenant' => $ctx['tenant']->slug])
        ->postJson("http://students-pr1.test/api/v1/student-imports/{$importId}/issue-credentials");

    $res->assertOk();
    $data = $res->json('data');
    expect(array_keys($data))->toBe([
        'import_batch_id',
        'issued_count',
        'skipped_already_logged_in',
        'failed_count',
        'is_partial',
        'credentials',
        'failed_students',
    ]);
    expect(array_keys($data['credentials'][0]))->toBe([
        'student_id',
        'name',
        'admission_number',
        'registration_number',
        'temporary_password',
        'expires_at',
    ]);
});
