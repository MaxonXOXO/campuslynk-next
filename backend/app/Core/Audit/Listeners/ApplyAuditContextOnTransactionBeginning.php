<?php

declare(strict_types=1);

namespace App\Core\Audit\Listeners;

use App\Core\Audit\AuditContext;
use Illuminate\Database\Events\TransactionBeginning;

final class ApplyAuditContextOnTransactionBeginning
{
    public function handle(TransactionBeginning $event): void
    {
        if ($event->connectionName !== 'tenant') {
            return;
        }

        if ($event->connection->transactionLevel() !== 1) {
            return;
        }

        /** @var AuditContext $auditContext */
        $auditContext = app(AuditContext::class);

        if (! $auditContext->isPopulated()) {
            return;
        }

        $auditContext->applyToConnection($event->connection);
    }
}
