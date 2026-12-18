<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\LegacyEtl\LegacyDumpInspector;
use Illuminate\Console\Command;

final class EtlLegacyInspectCommand extends Command
{
    protected $signature = 'etl:legacy-inspect
        {--file= : Path to legacy MariaDB .sql dump file}
        {--out= : Optional path to write JSON audit + draft mapping profile}
        {--mapping-only : Write only draft_mapping JSON to --out instead of the full inspection report}';

    protected $description = 'Inspect a legacy MariaDB SQL dump read-only, reporting anomalies and emitting a college-agnostic draft mapping profile.';

    public function handle(LegacyDumpInspector $inspector): int
    {
        $filePath = trim((string) ($this->option('file') ?? ''));
        if ($filePath === '' || ! is_file($filePath)) {
            $this->error('A valid --file path to a legacy .sql dump is required.');

            return self::FAILURE;
        }

        $report = $inspector->inspect($filePath);

        $this->info(sprintf('Scanned SQL dump [%s] (%d tables defined)', basename($filePath), $report['tables_total']));
        $this->table(
            ['Legacy Table', 'Rows'],
            array_map(
                static fn (string $table, int $count): array => [$table, (string) $count],
                array_keys($report['table_counts']),
                array_values($report['table_counts']),
            )
        );

        $distinct = $report['distinct'];
        $this->line('Branches found     : '.(implode(', ', $distinct['branches']) ?: '(none)'));
        $this->line('Designations found : '.(implode(', ', $distinct['designations']) ?: '(none)'));
        $this->line('Subject types found: '.(implode(', ', $distinct['subject_types']) ?: '(none)'));
        $this->line('Leave types found  : '.(implode(', ', $distinct['leave_types']) ?: '(none)'));

        $anomalies = $report['anomalies'];
        $this->line('Anomalies summary  : '.json_encode($anomalies, JSON_UNESCAPED_SLASHES));

        $outPath = trim((string) ($this->option('out') ?? ''));
        if ($outPath !== '') {
            $payload = (bool) $this->option('mapping-only') ? $report['draft_mapping'] : $report;
            $dir = dirname($outPath);
            if (! is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            file_put_contents($outPath, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $this->info(sprintf('Report written to [%s].', $outPath));
        }

        return self::SUCCESS;
    }
}
