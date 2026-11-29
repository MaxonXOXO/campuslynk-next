<?php

declare(strict_types=1);

namespace Tests\Feature\Organisation;

use App\Core\Tenancy\Services\TenantProvisioner;
use App\Core\Tenancy\TenantContext;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use App\Modules\Organisation\Actions\CreateBatchAction;
use App\Modules\Organisation\Database\Seeders\KeralaPolytechnicProfileSeeder;
use App\Modules\Organisation\Models\AcademicYear;
use App\Modules\Organisation\Models\Department;
use App\Modules\Organisation\Models\Program;
use App\Modules\Organisation\Models\Regulation;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Tenancy\TenancyTestHelper;

uses(TenancyTestHelper::class);

beforeEach(function () {
    $this->purgeAllTenantDatabases();
    $this->provisioner = app(TenantProvisioner::class);
    $this->tenantContext = app(TenantContext::class);
});

afterEach(function () {
    $this->purgeAllTenantDatabases();
});

it('requires expected_current_semester, rejects stale previews with 409, rejects S6/inactive with 422, and deduplicates Idempotency-Key replays', function () {
    config(['app_profile.deploy_profile' => 'cloud']);

    $tenant = $this->provisioner->provision('tenant_promote_guard', 'Promote Guard Poly', 'promoteguard.test', 'cloud');
    $this->tenantContext->setTenant($tenant);

    try {
        app(KeralaPolytechnicProfileSeeder::class)->run();

        $principal = User::create([
            'type' => 'staff',
            'name' => 'Principal Guard',
            'email' => 'principal@promoteguard.test',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
            'must_change_password' => false,
        ]);
        $principalRole = Role::where('key', 'principal')->firstOrFail();
        RoleAssignment::create([
            'user_id' => $principal->id,
            'role_id' => $principalRole->id,
            'scope_type' => 'institution',
            'scope_label' => 'i_carmel',
            'is_singleton' => true,
            'is_active' => true,
        ]);

        $deptCE = Department::where('code', 'CE')->firstOrFail();
        $progCE = Program::where('code', 'DCE')->firstOrFail();
        $acadYear = AcademicYear::where('label', '2026-27')->firstOrFail();
        $reg2021 = Regulation::where('code', 'REV2021')->firstOrFail();

        /** @var CreateBatchAction $createBatch */
        $createBatch = app(CreateBatchAction::class);
        $s6Batch = $createBatch->execute($progCE->id, $deptCE->id, $acadYear->id, $reg2021->id, 'CE S6 Terminal', 'regular', 6);
        $archivedBatch = $createBatch->execute($progCE->id, $deptCE->id, $acadYear->id, $reg2021->id, 'CE Archived S3', 'regular', 3);
        $archivedBatch->status = 'archived';
        $archivedBatch->save();
        $s1Batch = $createBatch->execute($progCE->id, $deptCE->id, $acadYear->id, $reg2021->id, 'CE S1 Idempotent', 'regular', 1);

        $token = $principal->createToken('principal_guard')->plainTextToken;

        // 1. Missing expected_current_semester -> 422
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("http://promoteguard.test/api/v1/batches/{$s1Batch->id}/promote", [])
            ->assertStatus(422);

        // 2. S6 batch promotion -> 422 Problem Details
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("http://promoteguard.test/api/v1/batches/{$s6Batch->id}/promote", [
                'expected_current_semester' => 6,
            ])
            ->assertStatus(422)
            ->assertHeader('Content-Type', 'application/problem+json');

        // 3. Non-active batch promotion -> 422 Problem Details
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("http://promoteguard.test/api/v1/batches/{$archivedBatch->id}/promote", [
                'expected_current_semester' => 3,
            ])
            ->assertStatus(422)
            ->assertHeader('Content-Type', 'application/problem+json');

        // 4. Replaying the same Idempotency-Key does not skip a semester
        $key = 'promo-idem-12345';

        $this->app['auth']->forgetGuards();
        $first = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Idempotency-Key' => $key,
        ])->postJson("http://promoteguard.test/api/v1/batches/{$s1Batch->id}/promote", [
            'expected_current_semester' => 1,
        ]);
        $first->assertStatus(200)
            ->assertJsonPath('data.current_semester', 2);

        $this->app['auth']->forgetGuards();
        $second = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Idempotency-Key' => $key,
        ])->postJson("http://promoteguard.test/api/v1/batches/{$s1Batch->id}/promote", [
            'expected_current_semester' => 1,
        ]);
        $second->assertStatus(200)
            ->assertJsonPath('data.current_semester', 2);

        // 5. Different Idempotency-Key with stale expected_current_semester -> 409 Conflict Problem Details
        $this->app['auth']->forgetGuards();
        $stale = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Idempotency-Key' => 'promo-idem-different-key',
        ])->postJson("http://promoteguard.test/api/v1/batches/{$s1Batch->id}/promote", [
            'expected_current_semester' => 1,
        ]);
        $stale->assertStatus(409)
            ->assertHeader('Content-Type', 'application/problem+json');

        $this->tenantContext->setTenant($tenant);
        expect($s1Batch->fresh()->current_semester)->toBe(2);
    } finally {
        $this->tenantContext->forget();
    }
});
