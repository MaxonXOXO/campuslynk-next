<?php

declare(strict_types=1);

use App\Core\Audit\ScopedActivity;
use App\Core\Tenancy\Services\TenantProvisioner;
use App\Core\Tenancy\TenantContext;
use App\Modules\Identity\Database\Seeders\RbacBaselineSeeder;
use App\Modules\Identity\Models\Permission;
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

    $this->tenant = $this->provisioner->provision('tenant_auditapi', 'Audit College', 'auditapi.test', 'cloud');
    $this->tenantContext->setTenant($this->tenant);
    app(RbacBaselineSeeder::class)->run();
    app(KeralaPolytechnicProfileSeeder::class)->run();

    $this->superAdmin = User::create([
        'type' => 'staff',
        'name' => 'IT Head',
        'email' => 'sa@auditapi.test',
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
        'name' => 'Dr. Principal',
        'email' => 'principal@auditapi.test',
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
        'email' => 'hod.ce@auditapi.test',
        'password' => 'Secret@123!',
        'must_change_password' => false,
        'status' => 'active',
    ]);
    RoleAssignment::create([
        'user_id' => $this->hodCe->id,
        'role_id' => Role::where('key', 'hod')->firstOrFail()->id,
        'scope_type' => 'department',
        'scope_label' => 'd_ce',
        'valid_from' => Carbon::now()->subDay(),
        'is_active' => true,
    ]);

    $this->hodMe = User::create([
        'type' => 'staff',
        'name' => 'ME HOD',
        'email' => 'hod.me@auditapi.test',
        'password' => 'Secret@123!',
        'must_change_password' => false,
        'status' => 'active',
    ]);
    RoleAssignment::create([
        'user_id' => $this->hodMe->id,
        'role_id' => Role::where('key', 'hod')->firstOrFail()->id,
        'scope_type' => 'department',
        'scope_label' => 'd_me',
        'valid_from' => Carbon::now()->subDay(),
        'is_active' => true,
    ]);

    $this->genCoord = User::create([
        'type' => 'staff',
        'name' => 'Gen Aided Coordinator',
        'email' => 'gencoord@auditapi.test',
        'password' => 'Secret@123!',
        'must_change_password' => false,
        'status' => 'active',
    ]);
    RoleAssignment::create([
        'user_id' => $this->genCoord->id,
        'role_id' => Role::where('key', 'gen_dept_coordinator')->firstOrFail()->id,
        'scope_type' => 'department',
        'scope_label' => 'd_gen_aided',
        'valid_from' => Carbon::now()->subDay(),
        'is_active' => true,
    ]);
});

afterEach(function () {
    $this->tenantContext->forget();
    $this->purgeAllTenantDatabases();
});

describe('Audit Logs API', function () {
    it('allows principal to see identity, organisation, rbac, and students but never security', function () {
        $this->tenantContext->setTenant($this->tenant);
        ScopedActivity::log('identity')->causedBy($this->superAdmin)->event('user.created')->log('Created user');
        ScopedActivity::log('organisation')->causedBy($this->superAdmin)->event('setup.step_updated')->log('Updated setup');
        ScopedActivity::log('rbac')->causedBy($this->superAdmin)->event('role_assignment.created')->log('Assigned role');
        ScopedActivity::log('students', 'd_ce', 'b_ce1')->causedBy($this->hodCe)->event('student.created')->log('Created student');
        ScopedActivity::log('security')->causedBy($this->superAdmin)->event('impersonation.started')->log('Impersonation started');

        $pToken = $this->principal->createToken('p_tok')->plainTextToken;

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$pToken}",
            'X-Tenant' => 'tenant_auditapi',
        ])->getJson('http://auditapi.test/api/v1/audit-logs')->assertOk();

        $logNames = collect($res->json('data'))->pluck('log_name')->unique()->all();
        expect($logNames)->toContain('identity', 'organisation', 'rbac', 'students')
            ->and($logNames)->not->toContain('security');

        $secRes = $this->withHeaders([
            'Authorization' => "Bearer {$pToken}",
            'X-Tenant' => 'tenant_auditapi',
        ])->getJson('http://auditapi.test/api/v1/audit-logs?log_name=security')->assertOk();
        expect($secRes->json('data'))->toBe([]);
    });

    it('enforces default-deny (log_name, event) allowlist for super_admin and hides unlisted log names and academic events', function () {
        $this->tenantContext->setTenant($this->tenant);

        // Allowlisted events across log_names
        ScopedActivity::log('identity')->causedBy($this->superAdmin)->event('user.created')->log('Created user');
        ScopedActivity::log('security')->causedBy($this->superAdmin)->event('impersonation.started')->log('Impersonation started');
        ScopedActivity::log('rbac')->causedBy($this->superAdmin)->event('role_assignment.created')->log('Assigned role');
        ScopedActivity::log('students', 'd_ce', 'b_ce1')->causedBy($this->hodCe)->event('student_credentials.batch_issued')->log('Issued credentials');
        ScopedActivity::log('students', 'd_ce', 'b_ce1')->causedBy($this->hodCe)->event('student_credentials.reset')->log('Reset credentials');
        ScopedActivity::log('organisation')->causedBy($this->superAdmin)->event('setup.step_updated')->log('Setup updated');

        // Non-allowlisted events (academic student/org events + unlisted log_name)
        ScopedActivity::log('students', 'd_ce', 'b_ce1')->causedBy($this->hodCe)->event('student.created')->log('Created student');
        ScopedActivity::log('students', 'd_ce', 'b_ce1')->causedBy($this->hodCe)->event('student_import.committed')->log('Committed import');
        ScopedActivity::log('organisation', 'd_ce', 'b_ce1')->causedBy($this->hodCe)->event('sub_batch.created')->log('Created sub-batch');
        ScopedActivity::log('custom_unlisted')->causedBy($this->superAdmin)->event('user.created')->log('Unlisted log name');

        $saToken = $this->superAdmin->createToken('sa_tok')->plainTextToken;

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$saToken}",
            'X-Tenant' => 'tenant_auditapi',
        ])->getJson('http://auditapi.test/api/v1/audit-logs')->assertOk();

        $pairs = collect($res->json('data'))
            ->map(fn (array $row): string => ($row['log_name'] ?? '').':'.($row['event'] ?? ''))
            ->all();

        expect($pairs)->toContain(
            'identity:user.created',
            'security:impersonation.started',
            'rbac:role_assignment.created',
            'students:student_credentials.batch_issued',
            'students:student_credentials.reset',
            'organisation:setup.step_updated'
        )->and($pairs)->not->toContain(
            'students:student.created',
            'students:student_import.committed',
            'organisation:sub_batch.created',
            'custom_unlisted:user.created'
        );
    });

    it('scopes S1/S2 and S3+ student audit events to General Dept Coordinator, Home HOD, and Batch Tutor without cross-dept leaks', function () {
        $this->tenantContext->setTenant($this->tenant);

        $ceDept = Department::where('code', 'CE')->firstOrFail();
        $meDept = Department::where('code', 'ME')->firstOrFail();
        $genAided = Department::where('code', 'GEN_AIDED')->firstOrFail();
        $dceProg = Program::where('code', 'DCE')->firstOrFail();
        $dmeProg = Program::where('code', 'DME')->firstOrFail();
        $reg = Regulation::firstOrFail();
        $ay = AcademicYear::firstOrFail();

        $createBatch = app(CreateBatchAction::class);

        $ceS1Batch = $createBatch->execute(
            programId: $dceProg->id,
            homeDepartmentId: $ceDept->id,
            academicYearId: $ay->id,
            regulationId: $reg->id,
            name: 'CE 2026 S1',
            entryType: 'regular',
            currentSemester: 1,
        );

        $meS3Batch = $createBatch->execute(
            programId: $dmeProg->id,
            homeDepartmentId: $meDept->id,
            academicYearId: $ay->id,
            regulationId: $reg->id,
            name: 'ME 2025 S3',
            entryType: 'regular',
            currentSemester: 3,
        );

        $s1Tutor = User::create([
            'type' => 'staff',
            'name' => 'S1 Tutor',
            'email' => 's1tutor@auditapi.test',
            'password' => 'Secret@123!',
            'must_change_password' => false,
            'status' => 'active',
        ]);
        RoleAssignment::create([
            'user_id' => $s1Tutor->id,
            'role_id' => Role::where('key', 'tutor')->firstOrFail()->id,
            'scope_type' => 'batch',
            'scope_id' => $ceS1Batch->id,
            'scope_label' => $ceS1Batch->scope_label,
            'valid_from' => Carbon::now()->subDay(),
            'is_active' => true,
        ]);

        $meTutor = User::create([
            'type' => 'staff',
            'name' => 'ME Tutor',
            'email' => 'metutor@auditapi.test',
            'password' => 'Secret@123!',
            'must_change_password' => false,
            'status' => 'active',
        ]);
        RoleAssignment::create([
            'user_id' => $meTutor->id,
            'role_id' => Role::where('key', 'tutor')->firstOrFail()->id,
            'scope_type' => 'batch',
            'scope_id' => $meS3Batch->id,
            'scope_label' => $meS3Batch->scope_label,
            'valid_from' => Carbon::now()->subDay(),
            'is_active' => true,
        ]);

        // Log S1 event (managing = GEN_AIDED, home = CE, batch = b_ce_s1_test) with PII
        ScopedActivity::log('students', $genAided->scope_label, $ceS1Batch->scope_label)
            ->causedBy($this->genCoord)
            ->event('student.created')
            ->withProperties([
                'batch_id' => $ceS1Batch->id,
                'date_of_birth' => '2007-05-14',
                'birth_place' => 'Kottayam',
                'guardian_mobile' => '9876543210',
                'guardian_phone_number' => '9123456780',
                'aadhaar_number' => '123456789012',
                'home_address' => '42 College Road',
            ])
            ->log('S1 student created');

        // Log ME S3 event
        ScopedActivity::log('students', $meDept->scope_label, $meS3Batch->scope_label)
            ->causedBy($this->hodMe)
            ->event('student.created')
            ->log('ME S3 student created');

        // Log pre-existing untagged row (NULL scope columns)
        ScopedActivity::log('identity')
            ->causedBy($this->superAdmin)
            ->event('user.created')
            ->log('Untagged legacy event');

        // 1. General Dept Coordinator sees S1, not ME S3, not untagged
        $genToken = $this->genCoord->createToken('gen_tok')->plainTextToken;
        $genRes = $this->withHeaders([
            'Authorization' => "Bearer {$genToken}",
            'X-Tenant' => 'tenant_auditapi',
        ])->getJson('http://auditapi.test/api/v1/audit-logs')->assertOk();
        $genDescs = collect($genRes->json('data'))->pluck('description')->all();
        expect($genDescs)->toContain('S1 student created')
            ->and($genDescs)->not->toContain('ME S3 student created', 'Untagged legacy event')
            ->and($genRes->json('data.0.properties.date_of_birth'))->toBe('[REDACTED]')
            ->and($genRes->json('data.0.properties.birth_place'))->toBe('[REDACTED]')
            ->and($genRes->json('data.0.properties.aadhaar_number'))->toBe('[REDACTED]')
            ->and($genRes->json('data.0.properties.home_address'))->toBe('[REDACTED]')
            ->and($genRes->json('data.0.properties.guardian_mobile'))->toBe('******3210')
            ->and($genRes->json('data.0.properties.guardian_phone_number'))->toBe('******6780');

        // 2. CE Home HOD sees S1 (via home_path), not ME S3, not untagged, with PII masked
        $this->app['auth']->forgetGuards();
        $this->tenantContext->setTenant($this->tenant);
        $ceToken = $this->hodCe->createToken('ce_tok')->plainTextToken;
        $ceRes = $this->withHeaders([
            'Authorization' => "Bearer {$ceToken}",
            'X-Tenant' => 'tenant_auditapi',
        ])->getJson('http://auditapi.test/api/v1/audit-logs')->assertOk();
        $ceDescs = collect($ceRes->json('data'))->pluck('description')->all();
        expect($ceDescs)->toContain('S1 student created')
            ->and($ceDescs)->not->toContain('ME S3 student created', 'Untagged legacy event')
            ->and($ceRes->json('data.0.properties.date_of_birth'))->toBe('[REDACTED]')
            ->and($ceRes->json('data.0.properties.guardian_phone_number'))->toBe('******6780')
            ->and($ceRes->json('data.0.properties.guardian_mobile'))->toBe('******3210');

        // 3. S1 Tutor sees S1 only, with PII masked
        $this->app['auth']->forgetGuards();
        $this->tenantContext->setTenant($this->tenant);
        $s1TutorToken = $s1Tutor->createToken('s1t_tok')->plainTextToken;
        $s1TutorRes = $this->withHeaders([
            'Authorization' => "Bearer {$s1TutorToken}",
            'X-Tenant' => 'tenant_auditapi',
        ])->getJson('http://auditapi.test/api/v1/audit-logs')->assertOk();
        $s1TutorDescs = collect($s1TutorRes->json('data'))->pluck('description')->all();
        expect($s1TutorDescs)->toContain('S1 student created')
            ->and($s1TutorDescs)->not->toContain('ME S3 student created', 'Untagged legacy event')
            ->and($s1TutorRes->json('data.0.properties.date_of_birth'))->toBe('[REDACTED]')
            ->and($s1TutorRes->json('data.0.properties.home_address'))->toBe('[REDACTED]')
            ->and($s1TutorRes->json('data.0.properties.guardian_phone_number'))->toBe('******6780')
            ->and($s1TutorRes->json('data.0.properties.guardian_mobile'))->toBe('******3210');

        // 4. ME HOD and ME Tutor do not see S1
        $this->app['auth']->forgetGuards();
        $this->tenantContext->setTenant($this->tenant);
        $meToken = $this->hodMe->createToken('me_tok')->plainTextToken;
        $meRes = $this->withHeaders([
            'Authorization' => "Bearer {$meToken}",
            'X-Tenant' => 'tenant_auditapi',
        ])->getJson('http://auditapi.test/api/v1/audit-logs')->assertOk();
        expect(collect($meRes->json('data'))->pluck('description')->all())
            ->toContain('ME S3 student created')
            ->not->toContain('S1 student created');

        $this->app['auth']->forgetGuards();
        $this->tenantContext->setTenant($this->tenant);
        $meTutorToken = $meTutor->createToken('met_tok')->plainTextToken;
        $meTutorRes = $this->withHeaders([
            'Authorization' => "Bearer {$meTutorToken}",
            'X-Tenant' => 'tenant_auditapi',
        ])->getJson('http://auditapi.test/api/v1/audit-logs')->assertOk();
        expect(collect($meTutorRes->json('data'))->pluck('description')->all())
            ->toContain('ME S3 student created')
            ->not->toContain('S1 student created');
    });

    it('denies GET /audit-logs with 403 for academic_coordinator, lecturer, and student and separates audit.forensic.view', function () {
        $this->tenantContext->setTenant($this->tenant);

        foreach (['academic_coordinator', 'lecturer', 'student'] as $roleKey) {
            $this->tenantContext->setTenant($this->tenant);
            $user = User::create([
                'type' => $roleKey === 'student' ? 'student' : 'staff',
                'name' => "Test {$roleKey}",
                'email' => "{$roleKey}@auditapi.test",
                'password' => 'Secret@123!',
                'must_change_password' => false,
                'status' => 'active',
            ]);
            RoleAssignment::create([
                'user_id' => $user->id,
                'role_id' => Role::where('key', $roleKey)->firstOrFail()->id,
                'scope_type' => $roleKey === 'student' ? 'own' : ($roleKey === 'academic_coordinator' ? 'stream' : 'department'),
                'scope_label' => $roleKey === 'student' ? "u_{$user->id}" : ($roleKey === 'academic_coordinator' ? 's_sf' : 'd_ce'),
                'valid_from' => Carbon::now()->subDay(),
                'is_active' => true,
            ]);

            $this->app['auth']->forgetGuards();
            $token = $user->createToken("tok_{$roleKey}")->plainTextToken;
            $this->withHeaders([
                'Authorization' => "Bearer {$token}",
                'X-Tenant' => 'tenant_auditapi',
            ])->getJson('http://auditapi.test/api/v1/audit-logs')->assertForbidden();
        }

        // Verify audit.forensic.view exists and is NOT bound to super_admin, principal, hod, or tutor
        $this->tenantContext->setTenant($this->tenant);
        $forensicPerm = Permission::where('key', 'audit.forensic.view')->with('roles')->firstOrFail();
        expect($forensicPerm->roles->pluck('key')->all())->toBe([]);
    });

    it('never writes or returns passwords, password hashes, or bearer tokens in audit log properties', function () {
        $this->tenantContext->setTenant($this->tenant);
        ScopedActivity::log('identity')
            ->causedBy($this->superAdmin)
            ->event('user.created')
            ->withProperties([
                'safe_field' => 'ok',
                'password' => 'PlainSecret#2026!',
                'password_hash' => '$argon2id$v=19$m=65536,t=4,p=1$fakehash',
                'access_token' => '1|supersecrettokenvalue',
                'nested' => [
                    'temporary_password' => 'TempPass#99',
                    'api_secret' => 'sec_live_123',
                ],
            ])
            ->log('Sensitive property test');

        $saToken = $this->superAdmin->createToken('sa_tok')->plainTextToken;

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$saToken}",
            'X-Tenant' => 'tenant_auditapi',
        ])->getJson('http://auditapi.test/api/v1/audit-logs?event=user.created')->assertOk();

        $body = json_encode($res->json('data'));
        expect($body)->not->toContain('PlainSecret#2026!')
            ->and($body)->not->toContain('$argon2id$')
            ->and($body)->not->toContain('1|supersecrettokenvalue')
            ->and($body)->not->toContain('TempPass#99')
            ->and($body)->not->toContain('sec_live_123')
            ->and($res->json('data.0.properties.password'))->toBe('[REDACTED]')
            ->and($res->json('data.0.properties.nested.temporary_password'))->toBe('[REDACTED]')
            ->and($res->json('data.0.properties.safe_field'))->toBe('ok');
    });

    it('enforces per_page max 100 and searches only event, log_name, and causer name without matching JSON properties', function () {
        $this->tenantContext->setTenant($this->tenant);
        ScopedActivity::log('identity')
            ->causedBy($this->superAdmin)
            ->event('user.updated')
            ->withProperties(['hidden_note' => 'secret_json_needle_xyz'])
            ->log('Marker entry');

        $saToken = $this->superAdmin->createToken('sa_tok')->plainTextToken;

        $this->withHeaders([
            'Authorization' => "Bearer {$saToken}",
            'X-Tenant' => 'tenant_auditapi',
        ])->getJson('http://auditapi.test/api/v1/audit-logs?per_page=101')->assertStatus(422);

        $jsonSearch = $this->withHeaders([
            'Authorization' => "Bearer {$saToken}",
            'X-Tenant' => 'tenant_auditapi',
        ])->getJson('http://auditapi.test/api/v1/audit-logs?search=secret_json_needle_xyz')->assertOk();
        expect($jsonSearch->json('data'))->toBe([]);

        $eventSearch = $this->withHeaders([
            'Authorization' => "Bearer {$saToken}",
            'X-Tenant' => 'tenant_auditapi',
        ])->getJson('http://auditapi.test/api/v1/audit-logs?search=user.updated')->assertOk();
        expect(count($eventSearch->json('data')))->toBe(1);

        $causerSearch = $this->withHeaders([
            'Authorization' => "Bearer {$saToken}",
            'X-Tenant' => 'tenant_auditapi',
        ])->getJson('http://auditapi.test/api/v1/audit-logs?search=IT%20Head')->assertOk();
        expect(count($causerSearch->json('data')))->toBeGreaterThanOrEqual(1);
    });
});
