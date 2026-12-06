<?php

declare(strict_types=1);

namespace App\Core\Audit\Commands;

use App\Core\Audit\AuditPartitionManager;
use App\Core\Tenancy\Models\Tenant;
use App\Core\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class MaintainAuditPartitionsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'audit:maintain-partitions
                            {--months-ahead=3 : Future months of partitions to pre-create}
                            {--retention-months=36 : Retention window in months (0 disables drops)}
                            {--dry-run : Check lead time without modifying partitions}';

    /**
     * @var string
     */
    protected $description = 'Pre-create future db_audit_events partitions and drop expired ones across all tenants';

    public function handle(TenantContext $tenantContext): int
    {
        $monthsAhead = max(1, (int) $this->option('months-ahead'));
        $retentionMonths = max(0, (int) $this->option('retention-months'));
        $dryRun = (bool) $this->option('dry-run');

        /** @var Collection<int, Tenant> $tenants */
        $tenants = Tenant::query()
            ->with(['database', 'license'])
            ->whereHas('database')
            ->get();

        if ($tenants->isEmpty()) {
            $this->info('No provisioned tenants found.');

            return self::SUCCESS;
        }

        $hasFailures = false;

        foreach ($tenants as $tenant) {
            $tenantContext->setTenant($tenant);

            try {
                $conn = DB::connection('tenant');
                $leadBefore = AuditPartitionManager::leadTimeMonths($conn);

                if ($leadBefore < 2) {
                    $message = sprintf(
                        'Audit partition lead time is below 2 months (%d) for tenant [%s].',
                        $leadBefore,
                        $tenant->slug
                    );
                    Log::warning($message, [
                        'tenant_id' => $tenant->id,
                        'tenant_slug' => $tenant->slug,
                        'lead_months' => $leadBefore,
                    ]);
                    $this->warn($message);
                }

                if ($dryRun) {
                    $this->line(sprintf('[dry-run] %s: lead=%d month(s)', $tenant->slug, $leadBefore));

                    continue;
                }

                $ensured = AuditPartitionManager::ensurePartitions($conn, $monthsAhead);
                $dropped = $retentionMonths > 0
                    ? AuditPartitionManager::dropExpiredPartitions($conn, $retentionMonths)
                    : [];

                $this->line(sprintf(
                    '%s: created=%d dropped=%d lead=%d month(s)',
                    $tenant->slug,
                    count($ensured['created']),
                    count($dropped),
                    $ensured['lead_months']
                ));
            } catch (Throwable $e) {
                $hasFailures = true;
                Log::error('Failed maintaining audit partitions for tenant.', [
                    'tenant_id' => $tenant->id,
                    'tenant_slug' => $tenant->slug,
                    'error' => $e->getMessage(),
                ]);
                $this->error(sprintf('%s: ERROR %s', $tenant->slug, $e->getMessage()));
            } finally {
                $tenantContext->forget();
            }
        }

        return $hasFailures ? self::FAILURE : self::SUCCESS;
    }
}
