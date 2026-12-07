<?php

declare(strict_types=1);

namespace Tests\Feature\Organisation;

use App\Core\Tenancy\Models\Tenant;
use App\Core\Tenancy\TenantContext;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use App\Modules\Organisation\Models\Batch;
use App\Modules\Organisation\Models\Institution;
use App\Modules\Organisation\Models\SubBatch;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Feature\Tenancy\TenancyTestHelper;

uses(TenancyTestHelper::class);

beforeEach(function () {
    $this->purgeAllTenantDatabases();
    $this->tenantContext = app(TenantContext::class);
});

afterEach(function () {
    $this->tenantContext->forget();
    $this->purgeAllTenantDatabases();
});

it('walks the complete Organisation flow on a cleanly provisioned baseline tenant via HTTP', function () {
    config(['app_profile.deploy_profile' => 'cloud']);

    // 1. Provision a baseline tenant using the real production artisan command
    $buffer = new BufferedOutput;
    $exitCode = Artisan::call('tenants:create', [
        'name' => 'Clean E2E Polytechnic',
        'slug' => 'clean_e2e',
        'domain' => 'cleane2e.test',
        '--profile' => 'cloud',
        '--seed-profile' => 'baseline',
        '--admin-name' => 'E2E Super Admin',
        '--admin-email' => 'superadmin@cleane2e.test',
    ], $buffer);
    $output = $buffer->fetch();
    expect($exitCode)->toBe(0);
    preg_match('/One-time Password:\s+(\S+)/', $output, $matches);
    $superAdminOneTimePass = $matches[1] ?? '';
    expect($superAdminOneTimePass)->not->toBeEmpty();

    /** @var Tenant $tenant */
    $tenant = Tenant::where('slug', 'clean_e2e')->firstOrFail();
    $this->tenantContext->setTenant($tenant);

    $institution = Institution::first();
    expect($institution)->not->toBeNull()
        ->and($institution?->scope_label)->toBe('i_clean_e2e');

    $asActor = function (string $token) {
        $this->app['auth']->forgetGuards();

        $headers = ['X-Tenant' => 'clean_e2e'];
        if ($token !== '') {
            $headers['Authorization'] = "Bearer {$token}";
        }

        return $this->withHeaders($headers);
    };

    $loginAndSetPassword = function (string $identifier, string $tempPassword, string $newPassword) use ($asActor): string {
        $login = $asActor('')
            ->postJson('http://cleane2e.test/api/v1/auth/login', [
                'identifier' => $identifier,
                'password' => $tempPassword,
                'device_name' => 'e2e-pest',
                'client' => 'web',
            ])
            ->assertOk();

        $token = (string) $login->json('data.token');

        $asActor($token)
            ->postJson('http://cleane2e.test/api/v1/auth/password/change', [
                'current_password' => $tempPassword,
                'new_password' => $newPassword,
            ])
            ->assertOk();

        return $token;
    };

    $superAdminToken = $loginAndSetPassword('superadmin@cleane2e.test', $superAdminOneTimePass, 'SuperAdminPass#2026!');

    // 2. As Super Admin: complete /setup steps, streams, departments, academic year, and /setup/complete
    $asActor($superAdminToken)
        ->getJson('http://cleane2e.test/api/v1/setup/status')
        ->assertOk();

    $asActor($superAdminToken)
        ->putJson('http://cleane2e.test/api/v1/setup/steps/institution_profile', [
            'name' => 'Clean E2E Polytechnic',
            'short_code' => 'CE2E',
            'board' => 'SBTE Kerala',
            'contact_email' => 'office@cleane2e.test',
        ])
        ->assertOk();

    $asActor($superAdminToken)
        ->putJson('http://cleane2e.test/api/v1/setup/steps/calendar_basics', [
            'working_days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'],
            'periods_per_day' => 2,
            'periods' => [
                ['index' => 1, 'start' => '09:00', 'end' => '09:55'],
                ['index' => 2, 'start' => '09:55', 'end' => '10:50'],
            ],
            'day_order_format' => 'numeric',
        ])
        ->assertOk();

    $asActor($superAdminToken)
        ->putJson('http://cleane2e.test/api/v1/setup/steps/signup_policy', [
            'student_self_registration_enabled' => false,
            'parent_self_registration_enabled' => false,
            'approval_mode' => 'manual',
        ])
        ->assertOk();

    $aidedStreamRes = $asActor($superAdminToken)
        ->postJson('http://cleane2e.test/api/v1/streams', [
            'code' => 'AIDED',
            'name' => 'Aided Stream',
        ])
        ->assertCreated();
    $aidedStreamId = (string) $aidedStreamRes->json('data.id');

    $ceDeptRes = $asActor($superAdminToken)
        ->postJson('http://cleane2e.test/api/v1/departments', [
            'stream_id' => $aidedStreamId,
            'code' => 'CE',
            'name' => 'Civil Engineering',
            'kind' => 'academic',
        ])
        ->assertCreated();
    $ceDeptId = (string) $ceDeptRes->json('data.id');
    $ceScopeLabel = (string) $ceDeptRes->json('data.scope_label');

    $genDeptRes = $asActor($superAdminToken)
        ->postJson('http://cleane2e.test/api/v1/departments', [
            'stream_id' => $aidedStreamId,
            'code' => 'GEN_AIDED',
            'name' => 'General Department (Aided)',
            'kind' => 'general',
        ])
        ->assertCreated();
    $genDeptId = (string) $genDeptRes->json('data.id');
    $genScopeLabel = (string) $genDeptRes->json('data.scope_label');

    $yearRes = $asActor($superAdminToken)
        ->postJson('http://cleane2e.test/api/v1/academic-years', [
            'label' => '2026-27',
            'start_date' => '2026-06-01',
            'end_date' => '2027-05-31',
            'is_current' => true,
        ])
        ->assertCreated();
    $yearId = (string) $yearRes->json('data.id');

    $asActor($superAdminToken)
        ->postJson('http://cleane2e.test/api/v1/setup/complete')
        ->assertOk()
        ->assertJsonPath('data.is_completed', true);

    // 3. Appoint Principal, then create & appoint ME HOD, Gen Coord, Tutor user, and View-Only Lecturer
    $appointRes = $asActor($superAdminToken)
        ->postJson('http://cleane2e.test/api/v1/principal/appoint', [
            'new_user' => [
                'name' => 'Dr. Principal E2E',
                'email' => 'principal@cleane2e.test',
            ],
            'order_record' => 'GO-E2E-001',
        ])
        ->assertCreated();

    $principalTempPassword = (string) $appointRes->json('data.temporary_password');
    $principalToken = $loginAndSetPassword('principal@cleane2e.test', $principalTempPassword, 'PrincipalPass#2026!');

    // 4. As Principal: create stream + temp department + ME department; edit CE name/code; delete empty temp dept
    $sfStreamRes = $asActor($principalToken)
        ->postJson('http://cleane2e.test/api/v1/streams', [
            'code' => 'SF',
            'name' => 'Self Financing',
        ])
        ->assertCreated();
    $sfStreamId = (string) $sfStreamRes->json('data.id');

    $meDeptRes = $asActor($principalToken)
        ->postJson('http://cleane2e.test/api/v1/departments', [
            'stream_id' => $aidedStreamId,
            'code' => 'ME',
            'name' => 'Mechanical Engineering',
            'kind' => 'academic',
        ])
        ->assertCreated();
    $meDeptId = (string) $meDeptRes->json('data.id');
    $meScopeLabel = (string) $meDeptRes->json('data.scope_label');

    $tempDeptRes = $asActor($principalToken)
        ->postJson('http://cleane2e.test/api/v1/departments', [
            'stream_id' => $sfStreamId,
            'code' => 'TEMP_D',
            'name' => 'Temporary Department',
            'kind' => 'academic',
        ])
        ->assertCreated();
    $tempDeptId = (string) $tempDeptRes->json('data.id');

    $asActor($principalToken)
        ->deleteJson("http://cleane2e.test/api/v1/departments/{$tempDeptId}")
        ->assertOk();

    // Create users & assign roles (ME HOD, Gen Dept Coordinator, Batch Tutor candidate, CE Lecturer)
    $createUser = function (string $name, string $email) use ($asActor, $principalToken, $loginAndSetPassword): array {
        $res = $asActor($principalToken)
            ->postJson('http://cleane2e.test/api/v1/users', [
                'type' => 'staff',
                'name' => $name,
                'email' => $email,
            ])
            ->assertCreated();

        $tempPass = (string) $res->json('data.temporary_password');
        $userId = (string) ($res->json('data.id') ?? $res->json('data.user.id'));
        $token = $loginAndSetPassword($email, $tempPass, 'StaffPass#2026!');

        return ['id' => $userId, 'token' => $token];
    };

    $meHod = $createUser('ME HOD', 'mehod@cleane2e.test');
    $genCoord = $createUser('Gen Coordinator', 'gencoord@cleane2e.test');
    $tutorUser = $createUser('Batch Tutor', 'tutor@cleane2e.test');
    $ceLecturer = $createUser('CE Lecturer', 'lecturer@cleane2e.test');

    $asActor($principalToken)->postJson('http://cleane2e.test/api/v1/role-assignments', [
        'user_id' => $meHod['id'],
        'role_key' => 'hod',
        'scope_type' => 'department',
        'scope_label' => $meScopeLabel,
    ])->assertCreated();

    $asActor($principalToken)->postJson('http://cleane2e.test/api/v1/role-assignments', [
        'user_id' => $genCoord['id'],
        'role_key' => 'gen_dept_coordinator',
        'scope_type' => 'department',
        'scope_label' => $genScopeLabel,
    ])->assertCreated();

    $asActor($principalToken)->postJson('http://cleane2e.test/api/v1/role-assignments', [
        'user_id' => $ceLecturer['id'],
        'role_key' => 'lecturer',
        'scope_type' => 'department',
        'scope_label' => $ceScopeLabel,
    ])->assertCreated();

    // Edit CE department name and code; assert scope_label and role assignments remain unchanged
    $this->tenantContext->setTenant($tenant);
    $ceRoleIdsBefore = RoleAssignment::where('scope_label', $ceScopeLabel)->pluck('id')->all();

    $asActor($principalToken)
        ->putJson("http://cleane2e.test/api/v1/departments/{$ceDeptId}", [
            'code' => 'CE_UPD',
            'name' => 'Civil Engineering Updated',
        ])
        ->assertOk()
        ->assertJsonPath('data.code', 'CE_UPD')
        ->assertJsonPath('data.scope_label', $ceScopeLabel);

    $this->tenantContext->setTenant($tenant);
    expect(RoleAssignment::where('scope_label', $ceScopeLabel)->pluck('id')->all())->toBe($ceRoleIdsBefore);

    // Restore CE code/name
    $asActor($principalToken)
        ->putJson("http://cleane2e.test/api/v1/departments/{$ceDeptId}", [
            'code' => 'CE',
            'name' => 'Civil Engineering',
        ])
        ->assertOk();

    // 5. As Principal: create regulation, programs, S1 batch; delete empty program (200) and in-use program/dept (409)
    $regRes = $asActor($principalToken)
        ->postJson('http://cleane2e.test/api/v1/regulations', [
            'code' => 'REV2026',
            'name' => 'Revision 2026',
            'effective_from_year' => 2026,
        ])
        ->assertCreated();
    $regId = (string) $regRes->json('data.id');

    $progRes = $asActor($principalToken)
        ->postJson('http://cleane2e.test/api/v1/programs', [
            'department_id' => $ceDeptId,
            'code' => 'DCE',
            'name' => 'Diploma in Civil Engineering',
            'duration_semesters' => 6,
        ])
        ->assertCreated();
    $dceProgId = (string) $progRes->json('data.id');

    $tempProgRes = $asActor($principalToken)
        ->postJson('http://cleane2e.test/api/v1/programs', [
            'department_id' => $ceDeptId,
            'code' => 'TEMP_P',
            'name' => 'Temporary Program',
            'duration_semesters' => 6,
        ])
        ->assertCreated();
    $tempProgId = (string) $tempProgRes->json('data.id');

    $asActor($principalToken)
        ->deleteJson("http://cleane2e.test/api/v1/programs/{$tempProgId}")
        ->assertOk();

    $batchRes = $asActor($principalToken)
        ->postJson('http://cleane2e.test/api/v1/batches', [
            'program_id' => $dceProgId,
            'home_department_id' => $ceDeptId,
            'academic_year_id' => $yearId,
            'regulation_id' => $regId,
            'name' => 'CE 2026-2029',
            'entry_type' => 'regular',
            'current_semester' => 1,
        ])
        ->assertCreated();
    $batchId = (string) $batchRes->json('data.id');
    $batchScopeLabel = (string) $batchRes->json('data.scope_label');

    // Program & department with batches cannot be deleted -> 409
    $asActor($principalToken)
        ->deleteJson("http://cleane2e.test/api/v1/programs/{$dceProgId}")
        ->assertStatus(409);

    $asActor($principalToken)
        ->deleteJson("http://cleane2e.test/api/v1/departments/{$ceDeptId}")
        ->assertStatus(409);

    // 6. Governance rule create, overlap 409, edit, delete + impact preview parity
    $createPreview = $asActor($principalToken)
        ->getJson("http://cleane2e.test/api/v1/governance-rules/impact-preview?home_department_id={$ceDeptId}&managing_department_id={$genDeptId}&semester_from=1&semester_to=2")
        ->assertOk();
    expect($createPreview->json('data.affected_batches_count'))->toBe(1);

    $govRes = $asActor($principalToken)
        ->postJson('http://cleane2e.test/api/v1/governance-rules', [
            'home_department_id' => $ceDeptId,
            'managing_department_id' => $genDeptId,
            'semester_from' => 1,
            'semester_to' => 2,
        ])
        ->assertCreated();
    $govRuleId = (string) $govRes->json('data.id');

    $asActor($principalToken)
        ->getJson("http://cleane2e.test/api/v1/batches/{$batchId}")
        ->assertOk()
        ->assertJsonPath('data.managing_department_id', $genDeptId);

    // Overlap -> 409
    $asActor($principalToken)
        ->postJson('http://cleane2e.test/api/v1/governance-rules', [
            'home_department_id' => $ceDeptId,
            'managing_department_id' => $genDeptId,
            'semester_from' => 2,
            'semester_to' => 3,
        ])
        ->assertStatus(409);

    // Edit & Delete parity
    $asActor($principalToken)
        ->putJson("http://cleane2e.test/api/v1/governance-rules/{$govRuleId}", [
            'semester_from' => 1,
            'semester_to' => 1,
        ])
        ->assertOk();

    $deletePreview = $asActor($principalToken)
        ->getJson("http://cleane2e.test/api/v1/governance-rules/impact-preview?rule_id={$govRuleId}")
        ->assertOk();
    expect($deletePreview->json('data.fallback_to_home_count'))->toBe(1);

    $asActor($principalToken)
        ->deleteJson("http://cleane2e.test/api/v1/governance-rules/{$govRuleId}")
        ->assertOk();

    $asActor($principalToken)
        ->getJson("http://cleane2e.test/api/v1/batches/{$batchId}")
        ->assertOk()
        ->assertJsonPath('data.managing_department_id', $ceDeptId);

    // Recreate S1-S2 -> GEN_AIDED rule for steps 7-8
    $govRes2 = $asActor($principalToken)
        ->postJson('http://cleane2e.test/api/v1/governance-rules', [
            'home_department_id' => $ceDeptId,
            'managing_department_id' => $genDeptId,
            'semester_from' => 1,
            'semester_to' => 2,
        ])
        ->assertCreated();
    $govRuleId = (string) $govRes2->json('data.id');

    // 7. Create lab and mentoring sub-batches; assert they inherit paths
    $labRes = $asActor($principalToken)
        ->postJson("http://cleane2e.test/api/v1/batches/{$batchId}/sub-batches", [
            'kind' => 'lab',
            'name' => 'Survey Lab 1',
        ])
        ->assertCreated();
    $labSubId = (string) $labRes->json('data.id');

    $mentorSubRes = $asActor($principalToken)
        ->postJson("http://cleane2e.test/api/v1/batches/{$batchId}/sub-batches", [
            'kind' => 'mentoring',
            'name' => 'Group A',
        ])
        ->assertCreated();

    expect($labRes->json('data.managing_path'))->toContain(".{$genScopeLabel}.")
        ->and($mentorSubRes->json('data.managing_path'))->toContain(".{$genScopeLabel}.");

    // 8. Assign S1/S2 tutor as Gen Coordinator, then promote S1 -> S2 -> S3 with stale 409 guard
    $tutorAssignRes = $asActor($genCoord['token'])
        ->postJson('http://cleane2e.test/api/v1/role-assignments', [
            'user_id' => $tutorUser['id'],
            'role_key' => 'tutor',
            'scope_type' => 'batch',
            'scope_label' => $batchScopeLabel,
        ])
        ->assertCreated();
    $tutorAssignId = (string) $tutorAssignRes->json('data.id');

    $asActor($genCoord['token'])
        ->getJson("http://cleane2e.test/api/v1/batches/{$batchId}/promotion-preview")
        ->assertOk()
        ->assertJsonPath('data.current_semester', 1)
        ->assertJsonPath('data.next_semester', 2)
        ->assertJsonPath('data.governance_transfers', false);

    $asActor($genCoord['token'])
        ->withHeaders(['Idempotency-Key' => 'e2e-s1-s2'])
        ->postJson("http://cleane2e.test/api/v1/batches/{$batchId}/promote", [
            'expected_current_semester' => 1,
        ])
        ->assertOk()
        ->assertJsonPath('data.current_semester', 2);

    $asActor($genCoord['token'])
        ->getJson("http://cleane2e.test/api/v1/batches/{$batchId}/promotion-preview")
        ->assertOk()
        ->assertJsonPath('data.current_semester', 2)
        ->assertJsonPath('data.next_semester', 3)
        ->assertJsonPath('data.governance_transfers', true);

    $asActor($genCoord['token'])
        ->withHeaders(['Idempotency-Key' => 'e2e-s2-s3'])
        ->postJson("http://cleane2e.test/api/v1/batches/{$batchId}/promote", [
            'expected_current_semester' => 2,
        ])
        ->assertOk()
        ->assertJsonPath('data.current_semester', 3)
        ->assertJsonPath('data.managing_department_id', $ceDeptId);

    // Assert sub-batch paths followed and S1/S2 tutor assignment archived
    $this->tenantContext->setTenant($tenant);
    expect(SubBatch::findOrFail($labSubId)->managing_path)->toContain(".{$ceScopeLabel}.")
        ->and(RoleAssignment::findOrFail($tutorAssignId)->is_active)->toBeFalse();

    // Stale expected_current_semester with new key -> 409
    $asActor($principalToken)
        ->withHeaders(['Idempotency-Key' => 'e2e-stale-s2'])
        ->postJson("http://cleane2e.test/api/v1/batches/{$batchId}/promote", [
            'expected_current_semester' => 2,
        ])
        ->assertStatus(409);

    // 9. As ME HOD: attempt read and write on CE's program, batch, sub-batch, and governance rule -> all 403
    $asActor($meHod['token'])->getJson("http://cleane2e.test/api/v1/programs/{$dceProgId}")->assertForbidden();
    $asActor($meHod['token'])->putJson("http://cleane2e.test/api/v1/programs/{$dceProgId}", ['name' => 'Hack'])->assertForbidden();
    $asActor($meHod['token'])->getJson("http://cleane2e.test/api/v1/batches/{$batchId}")->assertForbidden();
    $asActor($meHod['token'])->putJson("http://cleane2e.test/api/v1/batches/{$batchId}", ['name' => 'Hack'])->assertForbidden();
    $asActor($meHod['token'])->postJson("http://cleane2e.test/api/v1/batches/{$batchId}/sub-batches", ['kind' => 'lab', 'name' => 'Hack'])->assertForbidden();
    $asActor($meHod['token'])->putJson("http://cleane2e.test/api/v1/sub-batches/{$labSubId}", ['name' => 'Hack'])->assertForbidden();
    $asActor($meHod['token'])->putJson("http://cleane2e.test/api/v1/governance-rules/{$govRuleId}", ['managing_department_id' => $meDeptId])->assertForbidden();
    $asActor($meHod['token'])->deleteJson("http://cleane2e.test/api/v1/governance-rules/{$govRuleId}")->assertForbidden();

    // 10. As view-only user (CE Lecturer): lists succeed, writes are 403
    $asActor($ceLecturer['token'])->getJson('http://cleane2e.test/api/v1/departments')->assertOk();
    $asActor($ceLecturer['token'])->getJson('http://cleane2e.test/api/v1/programs')->assertOk();
    $asActor($ceLecturer['token'])->getJson('http://cleane2e.test/api/v1/batches')->assertOk();
    $asActor($ceLecturer['token'])->getJson("http://cleane2e.test/api/v1/batches/{$batchId}/sub-batches")->assertOk();
    $asActor($ceLecturer['token'])->getJson('http://cleane2e.test/api/v1/governance-rules')->assertOk();

    $asActor($ceLecturer['token'])->postJson('http://cleane2e.test/api/v1/programs', [
        'department_id' => $ceDeptId,
        'code' => 'NOPE',
        'name' => 'Nope',
    ])->assertForbidden();
    $asActor($ceLecturer['token'])->putJson("http://cleane2e.test/api/v1/batches/{$batchId}", ['name' => 'Nope'])->assertForbidden();
    $asActor($ceLecturer['token'])->postJson("http://cleane2e.test/api/v1/batches/{$batchId}/sub-batches", [
        'kind' => 'lab',
        'name' => 'Nope',
    ])->assertForbidden();
    $asActor($ceLecturer['token'])->postJson('http://cleane2e.test/api/v1/governance-rules', [
        'home_department_id' => $ceDeptId,
        'managing_department_id' => $genDeptId,
        'semester_from' => 4,
        'semester_to' => 5,
    ])->assertForbidden();
})->group('clean-tenant-e2e');
