<?php

declare(strict_types=1);

namespace App\Modules\Students\Console\Commands;

use App\Core\Tenancy\Models\Tenant;
use App\Core\Tenancy\TenantContext;
use App\Modules\Students\Services\LegacyEtl\LegacyStudentRollbackService;
use Illuminate\Console\Command;
use Throwable;

final class EtlStudentsRollbackCommand extends Command
{
    protected $signature = 'etl:students:rollback
        {--tenant= : Target tenant slug}
        {--run-id= : ETL run ULID to roll back}';

    protected $description = 'Roll back a tagged legacy student ETL run if no student has logged in or received credentials.';

    public function handle(LegacyStudentRollbackService $rollbackService, TenantContext $tenantContext): int
    {
        $tenantSlug = trim((string) ($this->option('tenant') ?? ''));
        if ($tenantSlug === '') {
            $this->error('The --tenant option is required.');

            return self::FAILURE;
        }

        $runId = trim((string) ($this->option('run-id') ?? ''));
        if ($runId === '') {
            $this->error('The --run-id option is required.');

            return self::FAILURE;
        }

        /** @var Tenant|null $tenant */
        $tenant = Tenant::query()->where('slug', $tenantSlug)->first();
        if ($tenant === null) {
            $this->error(sprintf('Tenant [%s] was not found.', $tenantSlug));

            return self::FAILURE;
        }

        $previousTenant = $tenantContext->getTenant();
        $tenantContext->setTenant($tenant);

        try {
            $result = $rollbackService->execute($runId);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            if ($previousTenant !== null) {
                $tenantContext->setTenant($previousTenant);
            } else {
                $tenantContext->forget();
            }
        }

        $this->info(sprintf(
            'ETL rollback completed for run [%s]: deleted %d students.',
            $result['run_id'],
            $result['deleted_students'],
        ));

        return self::SUCCESS;
    }
}
