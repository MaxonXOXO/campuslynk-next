<?php

declare(strict_types=1);

namespace App\Modules\Identity\Commands;

use App\Core\Audit\AuditContext;
use App\Core\Tenancy\Models\Tenant;
use App\Core\Tenancy\TenantContext;
use App\Modules\Identity\Models\ImpersonationSession;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PruneExpiredImpersonationSessionsCommand extends Command
{
    protected $signature = 'impersonation:prune-expired';

    protected $description = 'Stamp ended_at and ended_by=expired on expired impersonation sessions across active tenants';

    public function handle(TenantContext $tenantContext, AuditContext $auditContext): int
    {
        $runId = (string) Str::ulid();
        $totalPruned = 0;

        /** @var Tenant $tenant */
        foreach (Tenant::query()->where('status', 'active')->cursor() as $tenant) {
            $tenantContext->setTenant($tenant);
            $auditContext->populate(
                actorUserId: null,
                impersonatorUserId: null,
                requestId: $runId,
                source: 'console:impersonation:prune-expired',
            );

            try {
                $pruned = DB::connection('tenant')->transaction(static function (): int {
                    return ImpersonationSession::query()
                        ->whereNull('ended_at')
                        ->where('expires_at', '<=', DB::connection('tenant')->raw('now()'))
                        ->update([
                            'ended_at' => DB::connection('tenant')->raw('now()'),
                            'ended_by' => 'expired',
                            'updated_at' => DB::connection('tenant')->raw('now()'),
                        ]);
                });

                $totalPruned += $pruned;
            } finally {
                $auditContext->forget();
                $tenantContext->forget();
            }
        }

        $this->info("Pruned {$totalPruned} expired impersonation session(s).");

        return self::SUCCESS;
    }
}
