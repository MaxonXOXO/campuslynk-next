<?php

declare(strict_types=1);

namespace Tests\Feature\Organisation;

use App\Core\Modules\ModuleRegistry;
use App\Core\Tenancy\Services\TenantProvisioner;
use App\Core\Tenancy\TenantContext;
use App\Modules\Organisation\Actions\CreateBatchAction;
use App\Modules\Organisation\Actions\CreateProgramAction;
use App\Modules\Organisation\Actions\CreateRegulationAction;
use App\Modules\Organisation\Actions\SaveSetupStepAction;
use App\Modules\Organisation\Models\AcademicYear;
use App\Modules\Organisation\Models\Department;
use App\Modules\Organisation\Models\Institution;
use App\Modules\Organisation\Models\Stream;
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

it('creates a tenant-specific institution root node during baseline seeding', function () {
    config(['app_profile.deploy_profile' => 'cloud']);

    $tenant = $this->provisioner->provision('tenant_alpha', 'Alpha Polytechnic', 'alpha.test', 'cloud');
    $this->tenantContext->setTenant($tenant);

    try {
        app(ModuleRegistry::class)->seed('baseline');

        $inst = Institution::first();
        expect($inst)->not->toBeNull()
            ->and($inst?->name)->toBe('Alpha Polytechnic')
            ->and($inst?->code)->toBe('TENANT_ALPHA')
            ->and($inst?->scope_label)->toBe('i_tenant_alpha');
    } finally {
        $this->tenantContext->forget();
    }
});

it('creates and syncs the institution root node via SaveSetupStepAction so batch creation never 404s on unseeded tenants', function () {
    config(['app_profile.deploy_profile' => 'cloud']);

    $tenant = $this->provisioner->provision('tenant_beta', 'Beta College', 'beta.test', 'cloud');
    $this->tenantContext->setTenant($tenant);

    try {
        // Simulate a tenant bootstrapped with only RBAC (no Kerala profile seeder)
        app(ModuleRegistry::class)->seed('rbac');
        expect(Institution::count())->toBe(0);

        /** @var SaveSetupStepAction $saveStep */
        $saveStep = app(SaveSetupStepAction::class);
        $saveStep->execute('institution_profile', [
            'name' => 'Beta Polytechnic College',
            'short_code' => 'BPC',
            'board' => 'SBTE',
        ]);

        $inst = Institution::first();
        expect($inst)->not->toBeNull()
            ->and($inst?->name)->toBe('Beta Polytechnic College')
            ->and($inst?->code)->toBe('BPC')
            ->and($inst?->scope_label)->toBe('i_tenant_beta');

        // Re-saving institution_profile updates name/code while keeping scope_label immutable
        $saveStep->execute('institution_profile', [
            'name' => 'Beta Polytechnic Institute',
            'short_code' => 'BPI',
            'board' => 'SBTE',
        ]);

        $inst?->refresh();
        expect($inst?->name)->toBe('Beta Polytechnic Institute')
            ->and($inst?->code)->toBe('BPI')
            ->and($inst?->scope_label)->toBe('i_tenant_beta');

        // Creating a batch now succeeds with the tenant's own i_tenant_beta root path
        $stream = Stream::create(['code' => 'AIDED', 'name' => 'Aided', 'scope_label' => 's_aided']);
        $dept = Department::create([
            'code' => 'CT',
            'name' => 'Computer Engineering',
            'stream_id' => $stream->id,
            'funding_stream' => 'AIDED',
            'kind' => 'academic',
            'scope_label' => 'd_ct',
        ]);
        $program = app(CreateProgramAction::class)->execute($dept->id, 'DCT', 'Diploma in Computer Engineering', 6);
        $year = AcademicYear::create([
            'label' => '2026-27',
            'start_date' => '2026-06-01',
            'end_date' => '2027-05-31',
            'is_current' => true,
        ]);
        $regulation = app(CreateRegulationAction::class)->execute('REV2026', 'Revision 2026', 2026);

        $batch = app(CreateBatchAction::class)->execute(
            $program->id,
            $dept->id,
            $year->id,
            $regulation->id,
            'CT 2026-2029',
            'regular',
            1
        );

        expect($batch->home_path)->toStartWith('i_tenant_beta.s_aided.d_ct.p_dct.')
            ->and($batch->managing_path)->toStartWith('i_tenant_beta.s_aided.d_ct.p_dct.');
    } finally {
        $this->tenantContext->forget();
    }
});

