<?php

declare(strict_types=1);

namespace App\Modules\Students\Console\Commands;

use App\Core\Tenancy\Models\Tenant;
use App\Core\Tenancy\TenantContext;
use App\Modules\Students\Services\LegacyEtl\LegacyStudentCommitService;
use App\Modules\Students\Services\LegacyEtl\LegacyStudentDryRunService;
use Illuminate\Console\Command;
use JsonException;
use PDO;
use PDOException;

final class EtlStudentsCommand extends Command
{
    protected $signature = 'etl:students
        {--tenant= : Target tenant slug}
        {--source-host=127.0.0.1 : MariaDB host}
        {--source-port=3307 : MariaDB port}
        {--source-db=carmel_linx : MariaDB database name}
        {--source-user=root : MariaDB user}
        {--source-pass= : MariaDB password}
        {--mapping= : Path to classroom_id JSON mapping file}
        {--report= : Optional file path to write the sanitized JSON reconciliation report}
        {--dry-run : Run pre-flight checks and dry-run analysis without writing to the tenant database}
        {--commit : Commit imported rows to the tenant database}
        {--confirm-tenant= : Must match --tenant when --commit is set}';

    protected $description = 'Pre-flight, dry-run, and commit legacy Carmel student ETL from an ephemeral MariaDB source.';

    public function handle(
        LegacyStudentDryRunService $dryRunService,
        LegacyStudentCommitService $commitService,
        TenantContext $tenantContext,
    ): int {
        $isCommit = (bool) $this->option('commit');
        $isDryRun = (bool) $this->option('dry-run');

        if ($isCommit && $isDryRun) {
            $this->error('Specify either --dry-run or --commit, not both.');

            return self::FAILURE;
        }

        if (! $isCommit && ! $isDryRun) {
            $this->error('Specify --dry-run or --commit.');

            return self::FAILURE;
        }

        $tenantSlug = trim((string) ($this->option('tenant') ?? ''));
        if ($tenantSlug === '') {
            $this->error('The --tenant option is required.');

            return self::FAILURE;
        }

        if ($isCommit) {
            $confirmTenant = trim((string) ($this->option('confirm-tenant') ?? ''));
            if ($confirmTenant === '' || $confirmTenant !== $tenantSlug) {
                $this->error('Refusing --commit: --confirm-tenant must exactly match --tenant.');

                return self::FAILURE;
            }
        }

        $mappingPath = trim((string) ($this->option('mapping') ?? ''));
        if ($mappingPath === '' || ! is_file($mappingPath)) {
            $this->error('A valid --mapping JSON file path is required.');

            return self::FAILURE;
        }

        $mapping = $this->loadMapping($mappingPath);
        if ($mapping === null) {
            return self::FAILURE;
        }

        /** @var Tenant|null $tenant */
        $tenant = Tenant::query()->where('slug', $tenantSlug)->first();
        if ($tenant === null) {
            $this->error(sprintf('Tenant [%s] was not found.', $tenantSlug));

            return self::FAILURE;
        }

        $sourcePdo = $this->connectMariaDb();
        if ($sourcePdo === null) {
            return self::FAILURE;
        }

        $previousTenant = $tenantContext->getTenant();
        $tenantContext->setTenant($tenant);

        try {
            $result = $isCommit
                ? $commitService->execute($sourcePdo, $mapping)
                : $dryRunService->execute($sourcePdo, $mapping);
        } finally {
            if ($previousTenant !== null) {
                $tenantContext->setTenant($previousTenant);
            } else {
                $tenantContext->forget();
            }
        }

        if (! $result['ok']) {
            $this->error('ETL pre-flight check failed:');
            foreach ($result['preflight']['errors'] as $error) {
                $this->line(' - '.$error);
            }

            return self::FAILURE;
        }

        /** @var array<string, mixed> $report */
        $report = $result['report'];

        $reportPath = trim((string) ($this->option('report') ?? ''));
        if ($reportPath !== '') {
            $dir = dirname($reportPath);
            if (! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            file_put_contents($reportPath, json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
            $this->info(sprintf('Sanitized reconciliation report written to %s', $reportPath));
        }

        /** @var array<string, int> $summary */
        $summary = $report['summary'];
        if ($isCommit) {
            $this->info(sprintf('ETL commit completed (etl_run_id=%s).', (string) ($report['etl_run_id'] ?? '')));
            $this->line(sprintf(
                'source=%d created=%d skipped_existing=%d quarantined=%d failed=%d cleared_fields=%d',
                $summary['total_source_rows'],
                $summary['created'],
                $summary['skipped_existing'],
                $summary['quarantined'],
                $summary['failed'],
                $summary['cleared_fields_count'],
            ));

            if ($summary['failed'] > 0) {
                $this->error('Failed rows:');
                /** @var list<array{admission_number: string, reason_code: string}> $failedRows */
                $failedRows = $report['failed_rows'] ?? [];
                foreach ($failedRows as $failedRow) {
                    $this->line(sprintf(' - %s (%s)', $failedRow['admission_number'], $failedRow['reason_code']));
                }

                return self::FAILURE;
            }
        } else {
            $this->info('ETL dry-run completed (zero tenant writes).');
            $this->line(sprintf(
                'source=%d would_create=%d would_skip_existing=%d quarantined=%d cleared_fields=%d',
                $summary['total_source_rows'],
                $summary['would_create'],
                $summary['would_skip_existing'],
                $summary['quarantined'],
                $summary['cleared_fields_count'],
            ));
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, array{department_code: string, start_year: int, expected_semester: int}>|null
     */
    private function loadMapping(string $path): ?array
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            $this->error(sprintf('Unable to read mapping file [%s].', $path));

            return null;
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->error(sprintf('Invalid mapping JSON [%s]: %s', $path, $e->getMessage()));

            return null;
        }

        if (! is_array($decoded)) {
            $this->error('Mapping JSON must be an object keyed by classroom_id.');

            return null;
        }

        $validated = [];
        foreach ($decoded as $classroomId => $spec) {
            if (! is_string($classroomId) || trim($classroomId) === '' || ! is_array($spec)) {
                $this->error('Each mapping entry must have a non-empty string classroom_id and object spec.');

                return null;
            }
            if (! isset($spec['department_code'], $spec['start_year'], $spec['expected_semester'])) {
                $this->error(sprintf('Mapping entry [%s] must define department_code, start_year, and expected_semester.', $classroomId));

                return null;
            }

            $validated[trim($classroomId)] = [
                'department_code' => (string) $spec['department_code'],
                'start_year' => (int) $spec['start_year'],
                'expected_semester' => (int) $spec['expected_semester'],
            ];
        }

        return $validated;
    }

    private function connectMariaDb(): ?PDO
    {
        $host = (string) $this->option('source-host');
        $port = (int) $this->option('source-port');
        $db = (string) $this->option('source-db');
        $user = (string) $this->option('source-user');
        $pass = (string) ($this->option('source-pass') ?? '');

        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $db);

        try {
            return new PDO($dsn, $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $e) {
            $this->error(sprintf('Failed to connect to MariaDB source (%s:%d/%s): %s', $host, $port, $db, $e->getMessage()));

            return null;
        }
    }
}
