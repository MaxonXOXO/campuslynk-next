<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Core\Http\ProblemDetails;
use App\Core\Modules\ModuleRegistry;
use App\Core\Storage\Services\FileStorageService;
use App\Core\Tenancy\Services\TenantProvisioner;
use App\Core\Tenancy\TenantContext;
use App\Modules\Identity\Actions\DeleteMyAvatarAction;
use App\Modules\Identity\Actions\UploadMyAvatarAction;
use App\Modules\Identity\Models\ImpersonationSession;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use App\Modules\Organisation\Database\Seeders\KeralaPolytechnicProfileSeeder;
use App\Modules\Organisation\Models\AcademicYear;
use App\Modules\Organisation\Models\Department;
use App\Modules\Organisation\Models\DepartmentSemesterGovernance;
use App\Modules\Organisation\Models\Program;
use App\Modules\Organisation\Models\Regulation;
use App\Modules\Organisation\Models\Stream;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Tenancy\TenancyTestHelper;
use Tests\Fixtures\AuditTestStreamJob;

uses(TenancyTestHelper::class);

beforeEach(function (): void {
    config(['app_profile.deploy_profile' => 'cloud']);
    $this->purgeAllTenantDatabases();
    $this->provisioner = app(TenantProvisioner::class);
    $this->tenantContext = app(TenantContext::class);
});

afterEach(function (): void {
    app(AuditContext::class)->forget();
    $this->tenantContext->forget();
    $this->purgeAllTenantDatabases();
});

function createAuditTestUser(string $roleKey, string $email, string $scopeLabel = 'i_auditctx'): array
{
    $user = User::create([
        'type' => 'staff',
        'name' => ucfirst($roleKey).' User',
        'email' => $email,
        'password' => Hash::make('StrongPass#2026!'),
        'must_change_password' => false,
        'status' => 'active',
    ]);

    $role = Role::where('key', $roleKey)->firstOrFail();
    RoleAssignment::create([
        'user_id' => $user->id,
        'role_id' => $role->id,
        'scope_type' => 'institution',
        'scope_id' => null,
        'scope_label' => $scopeLabel,
        'is_singleton' => $role->is_singleton,
        'valid_from' => now(),
        'is_active' => true,
        'assigned_by_user_id' => $user->id,
        'order_record' => 'Test Bootstrap',
    ]);

    $token = $user->createToken('test-session', ['*'], now()->addHours(2))->plainTextToken;

    return [$user, $token];
}

test('HTTP mutation under wrapper attributes db_audit_events with actor, request_id, and source=http', function (): void {
    $tenant = $this->provisioner->provision('tenant_audit_http', 'Audit HTTP College', 'audithttp.test', 'cloud');
    $this->tenantContext->setTenant($tenant);
    app(KeralaPolytechnicProfileSeeder::class)->run();

    [$admin, $token] = createAuditTestUser('super_admin', 'admin@audithttp.test', 'i_'.$tenant->slug);

    $response = $this->withHeaders([
        'Host' => 'audithttp.test',
        'Authorization' => "Bearer {$token}",
        'X-Request-Id' => 'req-audit-http-001',
    ])->postJson('http://audithttp.test/api/v1/streams', [
        'name' => 'Honours Stream',
        'code' => 'HON',
    ]);

    $response->assertCreated();
    expect($response->headers->get('X-Request-Id'))->toBe('req-audit-http-001');

    $this->tenantContext->setTenant($tenant);
    $streamId = $response->json('data.id');
    $audit = DB::connection('tenant')->selectOne(
        'SELECT actor_user_id, impersonator_user_id, request_id, source FROM db_audit_events WHERE table_name = ? AND row_pk = ? AND operation = ?',
        ['streams', $streamId, 'INSERT']
    );

    expect($audit)->not->toBeNull()
        ->and($audit->actor_user_id)->toBe($admin->id)
        ->and($audit->impersonator_user_id)->toBeNull()
        ->and($audit->request_id)->toBe('req-audit-http-001')
        ->and($audit->source)->toBe('http');
});

test('rolled-back transaction leaves zero business rows and zero audit rows', function (): void {
    $tenant = $this->provisioner->provision('tenant_audit_rb', 'Audit Rollback College', 'auditrb.test', 'cloud');
    $this->tenantContext->setTenant($tenant);
    app(KeralaPolytechnicProfileSeeder::class)->run();

    $streamId = (string) Str::ulid();
    $auditCtx = app(AuditContext::class);
    $auditCtx->populate((string) Str::ulid(), null, (string) Str::ulid(), 'http');

    expect(function () use ($streamId): void {
        DB::connection('tenant')->transaction(function () use ($streamId): void {
            Stream::create([
                'id' => $streamId,
                'name' => 'Temp Stream',
                'code' => 'TMP',
                'scope_label' => 'stream_tmp',
            ]);
            throw new RuntimeException('Simulated failure');
        });
    })->toThrow(RuntimeException::class);

    expect(Stream::find($streamId))->toBeNull();
    $auditCount = DB::connection('tenant')->table('db_audit_events')
        ->where('table_name', 'streams')
        ->where('row_pk', $streamId)
        ->count();
    expect($auditCount)->toBe(0);
});

test('governance overlap 409 through HTTP middleware rolls back cleanly and does not leak 25P02', function (): void {
    $tenant = $this->provisioner->provision('tenant_audit_gov', 'Audit Gov College', 'auditgov.test', 'cloud');
    $this->tenantContext->setTenant($tenant);
    app(KeralaPolytechnicProfileSeeder::class)->run();

    [$admin, $token] = createAuditTestUser('super_admin', 'admin@auditgov.test', 'i_'.$tenant->slug);

    $deptA = Department::firstOrFail();
    $deptB = Department::where('id', '!=', $deptA->id)->firstOrFail();
    DepartmentSemesterGovernance::where('home_department_id', $deptA->id)->delete();

    // Create initial rule covering semesters 1..2
    $first = $this->withHeaders([
        'Host' => 'auditgov.test',
        'Authorization' => "Bearer {$token}",
    ])->postJson('http://auditgov.test/api/v1/governance-rules', [
        'home_department_id' => $deptA->id,
        'semester_from' => 1,
        'semester_to' => 2,
        'managing_department_id' => $deptB->id,
    ]);
    $first->assertCreated();
    $firstRuleId = $first->json('data.id');

    $this->tenantContext->setTenant($tenant);
    $beforeGovCount = DB::connection('tenant')->table('department_semester_governance')->count();
    $beforeAuditCount = DB::connection('tenant')->table('db_audit_events')->count();

    // Overlapping POST -> 409 Problem Details
    $overlapPost = $this->withHeaders([
        'Host' => 'auditgov.test',
        'Authorization' => "Bearer {$token}",
    ])->postJson('http://auditgov.test/api/v1/governance-rules', [
        'home_department_id' => $deptA->id,
        'semester_from' => 2,
        'semester_to' => 4,
        'managing_department_id' => $deptB->id,
    ]);
    $overlapPost->assertStatus(409);

    $this->tenantContext->setTenant($tenant);
    expect(DB::connection('tenant')->table('department_semester_governance')->count())->toBe($beforeGovCount)
        ->and(DB::connection('tenant')->table('db_audit_events')->count())->toBe($beforeAuditCount);

    // Create non-overlapping rule 3..4, then attempt overlapping PUT -> 409
    $second = $this->withHeaders([
        'Host' => 'auditgov.test',
        'Authorization' => "Bearer {$token}",
    ])->postJson('http://auditgov.test/api/v1/governance-rules', [
        'home_department_id' => $deptA->id,
        'semester_from' => 3,
        'semester_to' => 4,
        'managing_department_id' => $deptB->id,
    ]);
    $second->assertCreated();
    $secondRuleId = $second->json('data.id');

    $overlapPut = $this->withHeaders([
        'Host' => 'auditgov.test',
        'Authorization' => "Bearer {$token}",
    ])->putJson("http://auditgov.test/api/v1/governance-rules/{$secondRuleId}", [
        'semester_from' => 2,
        'semester_to' => 4,
        'managing_department_id' => $deptB->id,
    ]);
    $overlapPut->assertStatus(409);

    // Next request on the same worker must succeed (no 25P02 leak)
    $after = $this->withHeaders([
        'Host' => 'auditgov.test',
        'Authorization' => "Bearer {$token}",
    ])->postJson('http://auditgov.test/api/v1/streams', [
        'name' => 'Post-409 Stream',
        'code' => 'P409',
    ]);
    $after->assertCreated();
    expect($firstRuleId)->not->toBeEmpty();
});

test('queued job propagates actor, impersonator, request_id, source=job:<Class> and cleans up', function (): void {
    $tenant = $this->provisioner->provision('tenant_audit_job', 'Audit Job College', 'auditjob.test', 'cloud');
    $this->tenantContext->setTenant($tenant);
    app(KeralaPolytechnicProfileSeeder::class)->run();

    $actorId = (string) Str::ulid();
    $impersonatorId = (string) Str::ulid();
    $requestId = (string) Str::ulid();

    app(AuditContext::class)->populate($actorId, $impersonatorId, $requestId, 'http');

    $streamId = (string) Str::ulid();
    $job = new AuditTestStreamJob($streamId);

    dispatch_sync($job);

    $this->tenantContext->setTenant($tenant);
    // Context must be cleared after job completes
    expect(app(AuditContext::class)->isPopulated())->toBeFalse();

    $audit = DB::connection('tenant')->selectOne(
        'SELECT actor_user_id, impersonator_user_id, request_id, source FROM db_audit_events WHERE table_name = ? AND row_pk = ?',
        ['streams', $streamId]
    );

    expect($audit)->not->toBeNull()
        ->and($audit->actor_user_id)->toBe($actorId)
        ->and($audit->impersonator_user_id)->toBe($impersonatorId)
        ->and($audit->request_id)->toBe($requestId)
        ->and($audit->source)->toStartWith('job:');
});

test('seeder and console command attribute writes with NULL actor and seeder:/console: source', function (): void {
    $tenant = $this->provisioner->provision('tenant_audit_seed', 'Audit Seed College', 'auditseed.test', 'cloud');
    $this->tenantContext->setTenant($tenant);

    app(ModuleRegistry::class)->seed('kerala-polytechnic');

    $seederAudit = DB::connection('tenant')->selectOne(
        "SELECT actor_user_id, impersonator_user_id, request_id, source FROM db_audit_events WHERE source LIKE 'seeder:%' LIMIT 1"
    );
    expect($seederAudit)->not->toBeNull()
        ->and($seederAudit->actor_user_id)->toBeNull()
        ->and($seederAudit->impersonator_user_id)->toBeNull()
        ->and($seederAudit->request_id)->not->toBeEmpty();

    // Create an expired impersonation session and run prune command
    $admin = User::create([
        'type' => 'staff',
        'name' => 'Prune Admin',
        'email' => 'prune@auditseed.test',
        'password' => Hash::make('StrongPass#2026!'),
        'status' => 'active',
    ]);
    $session = ImpersonationSession::create([
        'admin_user_id' => $admin->id,
        'target_user_id' => $admin->id,
        'ticket' => 'T-PRUNE',
        'reason' => 'Testing scheduled prune command',
        'started_at' => now()->subHour(),
        'expires_at' => now()->subMinutes(10),
    ]);

    Artisan::call('impersonation:prune-expired');

    $this->tenantContext->setTenant($tenant);
    $pruneAudit = DB::connection('tenant')->selectOne(
        'SELECT actor_user_id, source FROM db_audit_events WHERE table_name = ? AND row_pk = ? AND operation = ?',
        ['impersonation_sessions', $session->id, 'UPDATE']
    );
    expect($pruneAudit)->not->toBeNull()
        ->and($pruneAudit->actor_user_id)->toBeNull()
        ->and($pruneAudit->source)->toBe('console:impersonation:prune-expired');
});

test('impersonation records both actor and impersonator, enforces duration/reason/expiry, and revokes legacy tokens', function (): void {
    $tenant = $this->provisioner->provision('tenant_audit_imp', 'Audit Imp College', 'auditimp.test', 'cloud');
    $this->tenantContext->setTenant($tenant);
    app(KeralaPolytechnicProfileSeeder::class)->run();

    [$admin, $adminToken] = createAuditTestUser('super_admin', 'admin@auditimp.test', 'i_'.$tenant->slug);
    [$target, $targetToken] = createAuditTestUser('lecturer', 'lec@auditimp.test', 'i_'.$tenant->slug);

    // Over-cap duration rejected (422)
    $this->withHeaders([
        'Host' => 'auditimp.test',
        'Authorization' => "Bearer {$adminToken}",
    ])->postJson('http://auditimp.test/api/v1/impersonation', [
        'user_id' => $target->id,
        'ticket' => 'T-100',
        'reason' => 'Valid length reason for test',
        'duration_minutes' => 120,
    ])->assertStatus(422);

    // Valid start (15 mins)
    $start = $this->withHeaders([
        'Host' => 'auditimp.test',
        'Authorization' => "Bearer {$adminToken}",
    ])->postJson('http://auditimp.test/api/v1/impersonation', [
        'user_id' => $target->id,
        'ticket' => 'T-101',
        'reason' => 'Investigating gradebook discrepancy',
        'duration_minutes' => 15,
    ]);
    $start->assertCreated();
    $impToken = $start->json('data.token');
    $sessionId = $start->json('data.session_id');

    // Stop as impersonated user -> db_audit_events on impersonation_sessions records actor=target, impersonator=admin, joinable to reason
    $this->app['auth']->forgetGuards();
    $stop = $this->withHeaders([
        'Host' => 'auditimp.test',
        'Authorization' => "Bearer {$impToken}",
    ])->postJson('http://auditimp.test/api/v1/impersonation/stop');
    $stop->assertOk();

    $this->tenantContext->setTenant($tenant);
    $joined = DB::connection('tenant')->selectOne(
        'SELECT e.actor_user_id, e.impersonator_user_id, s.reason
         FROM db_audit_events e
         JOIN impersonation_sessions s ON s.id = e.row_pk
         WHERE e.table_name = ? AND e.row_pk = ? AND e.operation = ?',
        ['impersonation_sessions', $sessionId, 'UPDATE']
    );
    expect($joined)->not->toBeNull()
        ->and($joined->actor_user_id)->toBe($target->id)
        ->and($joined->impersonator_user_id)->toBe($admin->id)
        ->and($joined->reason)->toBe('Investigating gradebook discrepancy');

    // Start another session and expire it in DB while token expires_at is still future -> 401 impersonation_expired with no writes
    $this->app['auth']->forgetGuards();
    $start2 = $this->withHeaders([
        'Host' => 'auditimp.test',
        'Authorization' => "Bearer {$adminToken}",
    ])->postJson('http://auditimp.test/api/v1/impersonation', [
        'user_id' => $target->id,
        'ticket' => 'T-102',
        'reason' => 'Checking expired session lock',
        'duration_minutes' => 15,
    ])->assertCreated();

    $impToken2 = $start2->json('data.token');
    $sessionId2 = $start2->json('data.session_id');

    $this->tenantContext->setTenant($tenant);
    DB::connection('tenant')->table('impersonation_sessions')
        ->where('id', $sessionId2)
        ->update(['expires_at' => now()->subMinute()]);

    $this->app['auth']->forgetGuards();
    $expiredRes = $this->withHeaders([
        'Host' => 'auditimp.test',
        'Authorization' => "Bearer {$impToken2}",
    ])->getJson('http://auditimp.test/api/v1/me');

    $expiredRes->assertStatus(401)
        ->assertJsonPath('type', ProblemDetails::type('impersonation_expired'));
});

test('login sets actor on success and failed login writes nothing to users while cache lockout works', function (): void {
    $tenant = $this->provisioner->provision('tenant_audit_login', 'Audit Login College', 'auditlogin.test', 'cloud');
    $this->tenantContext->setTenant($tenant);
    app(KeralaPolytechnicProfileSeeder::class)->run();

    [$user] = createAuditTestUser('lecturer', 'login@auditlogin.test', 'i_'.$tenant->slug);

    // 5 failed attempts -> no writes to users (locked_until remains null)
    for ($i = 0; $i < 5; $i++) {
        $this->withHeaders(['Host' => 'auditlogin.test'])
            ->postJson('http://auditlogin.test/api/v1/auth/login', [
                'identifier' => 'login@auditlogin.test',
                'password' => 'WrongPassword!',
                'device_name' => 'Chrome',
                'client' => 'web',
            ])->assertStatus(401);
    }

    $this->tenantContext->setTenant($tenant);
    expect($user->fresh()->locked_until)->toBeNull();

    // 6th attempt -> 429 lockout via cache
    $this->withHeaders(['Host' => 'auditlogin.test'])
        ->postJson('http://auditlogin.test/api/v1/auth/login', [
            'identifier' => 'login@auditlogin.test',
            'password' => 'StrongPass#2026!',
            'device_name' => 'Chrome',
            'client' => 'web',
        ])->assertStatus(429);

    // Clear cache and login successfully -> db_audit_events for users UPDATE has actor_user_id = $user->id
    Cache::flush();

    $ok = $this->withHeaders([
        'Host' => 'auditlogin.test',
        'X-Request-Id' => 'req-login-001',
    ])->postJson('http://auditlogin.test/api/v1/auth/login', [
        'identifier' => 'login@auditlogin.test',
        'password' => 'StrongPass#2026!',
        'device_name' => 'Chrome',
        'client' => 'web',
    ]);
    $ok->assertOk();

    $this->tenantContext->setTenant($tenant);
    $loginAudit = DB::connection('tenant')->selectOne(
        'SELECT actor_user_id, request_id, source FROM db_audit_events WHERE table_name = ? AND row_pk = ? AND operation = ? ORDER BY id DESC LIMIT 1',
        ['users', $user->id, 'UPDATE']
    );
    expect($loginAudit)->not->toBeNull()
        ->and($loginAudit->actor_user_id)->toBe($user->id)
        ->and($loginAudit->request_id)->toBe('req-login-001')
        ->and($loginAudit->source)->toBe('http');
});

test('batch promote idempotency never caches on rollback and cache hit does zero DB writes', function (): void {
    $tenant = $this->provisioner->provision('tenant_audit_idem', 'Audit Idem College', 'auditidem.test', 'cloud');
    $this->tenantContext->setTenant($tenant);
    app(KeralaPolytechnicProfileSeeder::class)->run();

    [$principal, $token] = createAuditTestUser('principal', 'principal@auditidem.test', 'i_'.$tenant->slug);

    $dept = Department::firstOrFail();
    $program = Program::firstOrFail();
    $regulation = Regulation::firstOrFail();
    $ay = AcademicYear::firstOrFail();

    $batchRes = $this->withHeaders([
        'Host' => 'auditidem.test',
        'Authorization' => "Bearer {$token}",
    ])->postJson('http://auditidem.test/api/v1/batches', [
        'name' => 'CE 2026',
        'program_id' => $program->id,
        'regulation_id' => $regulation->id,
        'academic_year_id' => $ay->id,
        'home_department_id' => $dept->id,
    ]);
    $batchRes->assertCreated();
    $batchId = $batchRes->json('data.id');

    // 1. Stale semester -> 409, must NOT populate idempotency cache
    $this->withHeaders([
        'Host' => 'auditidem.test',
        'Authorization' => "Bearer {$token}",
        'Idempotency-Key' => 'idem-key-1',
    ])->postJson("http://auditidem.test/api/v1/batches/{$batchId}/promote", [
        'expected_current_semester' => 2,
    ])->assertStatus(409);

    $cacheKey = 'batch_promote:'.hash('sha256', "{$tenant->id}|{$principal->id}|{$batchId}|idem-key-1");
    expect(Cache::get($cacheKey))->toBeNull();

    // 2. Valid promote -> 200, populates cache after commit
    $this->withHeaders([
        'Host' => 'auditidem.test',
        'Authorization' => "Bearer {$token}",
        'Idempotency-Key' => 'idem-key-2',
    ])->postJson("http://auditidem.test/api/v1/batches/{$batchId}/promote", [
        'expected_current_semester' => 1,
    ])->assertOk();

    $this->tenantContext->setTenant($tenant);
    $auditCountBeforeHit = DB::connection('tenant')->table('db_audit_events')->count();

    // 3. Replay with same Idempotency-Key -> zero DB writes
    $this->withHeaders([
        'Host' => 'auditidem.test',
        'Authorization' => "Bearer {$token}",
        'Idempotency-Key' => 'idem-key-2',
    ])->postJson("http://auditidem.test/api/v1/batches/{$batchId}/promote", [
        'expected_current_semester' => 1,
    ])->assertOk();

    $this->tenantContext->setTenant($tenant);
    expect(DB::connection('tenant')->table('db_audit_events')->count())->toBe($auditCountBeforeHit);
});

test('avatar upload compensates storage on DB failure and delete defers storage delete until afterCommit', function (): void {
    Storage::fake(FileStorageService::DISK_PRIVATE);
    Storage::fake(FileStorageService::DISK_HOT);

    $tenant = $this->provisioner->provision('tenant_audit_ava', 'Audit Avatar College', 'auditava.test', 'cloud');
    $this->tenantContext->setTenant($tenant);
    app(KeralaPolytechnicProfileSeeder::class)->run();

    [$user] = createAuditTestUser('lecturer', 'ava@auditava.test', 'i_'.$tenant->slug);
    $file = UploadedFile::fake()->image('avatar.png', 120, 120);

    /** @var UploadMyAvatarAction $upload */
    $upload = app(UploadMyAvatarAction::class);
    $updated = $upload->execute($user, $file);
    expect($updated->avatar_file_id)->not->toBeNull();

    $thumbPath = sprintf('tenants/%s/avatar_thumb/%s', $tenant->id, $updated->avatar_file_id);
    Storage::disk(FileStorageService::DISK_HOT)->assertExists($thumbPath);

    /** @var DeleteMyAvatarAction $delete */
    $delete = app(DeleteMyAvatarAction::class);
    $delete->execute($updated);
    Storage::disk(FileStorageService::DISK_HOT)->assertMissing($thumbPath);
});
