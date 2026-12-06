<?php

declare(strict_types=1);

namespace App\Core\Audit;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\ConnectionInterface;

final class AuditPartitionManager
{
    /**
     * Ensure monthly partitions exist from the current month through +$monthsAhead months.
     *
     * @return array{created: list<string>, lead_months: int}
     */
    public static function ensurePartitions(
        ConnectionInterface $connection,
        int $monthsAhead = 3,
        ?CarbonInterface $now = null,
    ): array {
        $anchor = ($now !== null ? CarbonImmutable::instance($now) : CarbonImmutable::now('UTC'))
            ->setTimezone('UTC')
            ->startOfMonth();

        $created = [];

        for ($offset = 0; $offset <= $monthsAhead; $offset++) {
            $start = $anchor->addMonths($offset);
            $end = $start->addMonth();
            $partitionName = 'db_audit_events_'.$start->format('Y_m');

            $exists = $connection->selectOne(
                'SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = current_schema() AND c.relname = ?',
                [$partitionName]
            );

            if ($exists === null) {
                $fromIso = $start->format('Y-m-d H:i:sP');
                $toIso = $end->format('Y-m-d H:i:sP');

                $connection->statement(
                    "CREATE TABLE IF NOT EXISTS \"{$partitionName}\" PARTITION OF db_audit_events ".
                    "FOR VALUES FROM ('{$fromIso}') TO ('{$toIso}')"
                );
                $created[] = $partitionName;
            }
        }

        return [
            'created' => $created,
            'lead_months' => self::leadTimeMonths($connection, $anchor),
        ];
    }

    /**
     * Count how many future full months of partitions exist ahead of the current month.
     */
    public static function leadTimeMonths(
        ConnectionInterface $connection,
        ?CarbonInterface $now = null,
    ): int {
        $anchor = ($now !== null ? CarbonImmutable::instance($now) : CarbonImmutable::now('UTC'))
            ->setTimezone('UTC')
            ->startOfMonth();

        /** @var list<object{relname: string}> $rows */
        $rows = $connection->select(
            "SELECT c.relname
             FROM pg_inherits i
             JOIN pg_class parent ON parent.oid = i.inhparent
             JOIN pg_class c ON c.oid = i.inhrelid
             WHERE parent.relname = 'db_audit_events'
               AND c.relname ~ '^db_audit_events_[0-9]{4}_[0-9]{2}$'"
        );

        $maxMonth = null;
        foreach ($rows as $row) {
            if (preg_match('/^db_audit_events_(\d{4})_(\d{2})$/', $row->relname, $m) === 1) {
                $monthStart = CarbonImmutable::create((int) $m[1], (int) $m[2], 1, 0, 0, 0, 'UTC');
                if ($monthStart !== null && ($maxMonth === null || $monthStart->greaterThan($maxMonth))) {
                    $maxMonth = $monthStart;
                }
            }
        }

        if ($maxMonth === null || $maxMonth->lessThanOrEqualTo($anchor)) {
            return 0;
        }

        return (int) $anchor->diffInMonths($maxMonth);
    }

    /**
     * Drop monthly partitions whose data is strictly older than $retentionMonths.
     *
     * Note: DROP TABLE bypasses the row-level append-only trigger by design and
     * must only be invoked by the privileged maintenance command.
     *
     * @return list<string>
     */
    public static function dropExpiredPartitions(
        ConnectionInterface $connection,
        int $retentionMonths = 36,
        ?CarbonInterface $now = null,
    ): array {
        $cutoff = ($now !== null ? CarbonImmutable::instance($now) : CarbonImmutable::now('UTC'))
            ->setTimezone('UTC')
            ->startOfMonth()
            ->subMonths($retentionMonths);

        /** @var list<object{relname: string}> $rows */
        $rows = $connection->select(
            "SELECT c.relname
             FROM pg_inherits i
             JOIN pg_class parent ON parent.oid = i.inhparent
             JOIN pg_class c ON c.oid = i.inhrelid
             WHERE parent.relname = 'db_audit_events'
               AND c.relname ~ '^db_audit_events_[0-9]{4}_[0-9]{2}$'"
        );

        $dropped = [];
        foreach ($rows as $row) {
            if (preg_match('/^db_audit_events_(\d{4})_(\d{2})$/', $row->relname, $m) === 1) {
                $monthStart = CarbonImmutable::create((int) $m[1], (int) $m[2], 1, 0, 0, 0, 'UTC');
                if ($monthStart !== null && $monthStart->addMonth()->lessThanOrEqualTo($cutoff)) {
                    $connection->statement("DROP TABLE IF EXISTS \"{$row->relname}\"");
                    $dropped[] = $row->relname;
                }
            }
        }

        return $dropped;
    }
}
