<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Core\Tenancy\Models\Tenant;
use App\Core\Tenancy\TenantContext;
use App\Support\LegacyEtl\LegacyDumpImporter;
use Illuminate\Console\Command;
use JsonException;

final class EtlLegacyImportCommand extends Command
{
    protected $signature = 'etl:legacy-import
        {--file= : Path to legacy MariaDB .sql dump file}
        {--mapping= : Path to mapping profile JSON file}
        {--tenant= : Target tenant slug}
        {--waves=wave1,wave2,wave3 : Comma-separated waves to execute}
        {--report= : Optional path to write JSON reconciliation report}
        {--dry-run : Validate and simulate without writing to the tenant database}
        {--commit : Commit imported rows to the tenant database}
        {--confirm-tenant= : Must match --tenant when --commit is set}
        {--sync-passwords : Restore original legacy bcrypt passwords from SQL dump for imported accounts (requires --commit)}';

    protected $description = 'College-agnostic, idempotent 3-wave ETL importer from a legacy MariaDB SQL dump into a tenant database.';

    public function handle(
        LegacyDumpImporter $importer,
        TenantContext $tenantContext,
    ): int {
        $isCommit = (bool) $this->option('commit');
        $isDryRun = (bool) $this->option('dry-run');

        if ($isCommit === $isDryRun) {
            $this->error('Specify exactly one of --dry-run or --commit.');

            return self::FAILURE;
        }

        $tenantSlug = trim((string) ($this->option('tenant') ?? ''));
        if ($tenantSlug === '') {
            $this->error('The --tenant option is required.');

            return self::FAILURE;
        }

        if ($isCommit) {
            $confirm = trim((string) ($this->option('confirm-tenant') ?? ''));
            if ($confirm === '' || $confirm !== $tenantSlug) {
                $this->error('Refusing --commit: --confirm-tenant must exactly match --tenant.');

                return self::FAILURE;
            }
        }

        $filePath = trim((string) ($this->option('file') ?? ''));
        if ($filePath === '' || ! is_file($filePath)) {
            $this->error('A valid --file path to a legacy .sql dump is required.');

            return self::FAILURE;
        }

        $syncPasswords = (bool) $this->option('sync-passwords');
        if ($syncPasswords) {
            if (! $isCommit) {
                $this->error('The --sync-passwords option requires --commit and --confirm-tenant.');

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
                $syncResult = $importer->syncPasswords($filePath);
            } finally {
                if ($previousTenant !== null) {
                    $tenantContext->setTenant($previousTenant);
                } else {
                    $tenantContext->forget();
                }
            }

            if (! $syncResult['ok']) {
                foreach ($syncResult['errors'] as $err) {
                    $this->error(' - '.$err);
                }

                return self::FAILURE;
            }

            $this->info(sprintf(
                'Password sync completed for [%s]: staff=%d, students=%d, skipped=%d.',
                $tenantSlug,
                $syncResult['updated_staff'],
                $syncResult['updated_students'],
                $syncResult['skipped'],
            ));

            return self::SUCCESS;
        }

        $mappingPath = trim((string) ($this->option('mapping') ?? ''));
        if ($mappingPath === '' || ! is_file($mappingPath)) {
            $this->error('A valid --mapping JSON file path is required.');

            return self::FAILURE;
        }

        try {
            $decoded = json_decode((string) file_get_contents($mappingPath), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->error('Invalid JSON in mapping file: '.$e->getMessage());

            return self::FAILURE;
        }

        if (! is_array($decoded)) {
            $this->error('Mapping file must decode to a JSON object.');

            return self::FAILURE;
        }

        /** @var array<string, mixed> $mapping */
        $mapping = $decoded;
        if (isset($mapping['draft_mapping']) && is_array($mapping['draft_mapping'])) {
            /** @var array<string, mixed> $inner */
            $inner = $mapping['draft_mapping'];
            $mapping = $inner;
        }

        /** @var Tenant|null $tenant */
        $tenant = Tenant::query()->where('slug', $tenantSlug)->first();
        if ($tenant === null) {
            $this->error(sprintf('Tenant [%s] was not found.', $tenantSlug));

            return self::FAILURE;
        }

        $rawWaves = explode(',', (string) ($this->option('waves') ?? 'wave1,wave2,wave3'));
        $waves = array_values(array_filter(array_map('trim', $rawWaves), static fn (string $w): bool => $w !== ''));

        $previousTenant = $tenantContext->getTenant();
        $tenantContext->setTenant($tenant);

        try {
            $result = $importer->execute($filePath, $mapping, $isCommit, $waves);
        } finally {
            if ($previousTenant !== null) {
                $tenantContext->setTenant($previousTenant);
            } else {
                $tenantContext->forget();
            }
        }

        if (! $result['ok']) {
            $this->error('ETL pre-flight check failed:');
            foreach ($result['errors'] as $err) {
                $this->line(' - '.$err);
            }

            return self::FAILURE;
        }

        $this->info(sprintf('Legacy ETL [%s] completed for tenant [%s].', $result['mode'], $tenantSlug));
        $rows = [];
        foreach ($result['stats'] as $entity => $stat) {
            $rows[] = [
                $entity,
                (string) $stat['source_rows'],
                (string) $stat['created'],
                (string) $stat['skipped_existing'],
                (string) $stat['quarantined'],
            ];
        }
        $this->table(['Entity', 'Source', 'Created', 'Skipped', 'Quarantined'], $rows);

        $reportPath = trim((string) ($this->option('report') ?? ''));
        if ($reportPath !== '') {
            $dir = dirname($reportPath);
            if (! is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            file_put_contents($reportPath, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $this->info(sprintf('Reconciliation report written to [%s].', $reportPath));
        }

        return self::SUCCESS;
    }
}
