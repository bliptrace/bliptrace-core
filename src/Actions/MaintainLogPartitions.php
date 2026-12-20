<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Log retention + partition upkeep (run daily by bliptrace:logs:maintain).
 *  - Creates the current + next two monthly partitions (Postgres only).
 *  - Drops partitions whose whole range is older than bliptrace.logs.retention_days,
 *    then deletes the rows past it that remain (the default partition, the partly
 *    expired month, and every row on a non-partitioned database).
 *
 * Logs have one retention for every account: they are high-volume and short-lived, so
 * unlike occurrences no entitlement extends them.
 */
class MaintainLogPartitions
{
    public const TABLE = 'log_records';

    public const BATCH = 5000;

    private const AHEAD_MONTHS = 2;

    /** @return array{created: list<string>, dropped: list<string>, deleted: int, cutoff: string, dry_run: bool} */
    public function __invoke(?CarbonInterface $now = null, bool $dryRun = false): array
    {
        $now = CarbonImmutable::instance($now ?? now())->utc();
        $cutoff = $now->subDays($this->retentionDays());
        $pgsql = DB::getDriverName() === 'pgsql';

        $created = $pgsql ? $this->ensurePartitions($now, $dryRun) : [];
        $dropped = $pgsql ? $this->dropExpired($cutoff, $dryRun) : [];

        return [
            'created' => $created,
            'dropped' => $dropped,
            'deleted' => $this->deleteExpired($cutoff, $dryRun),
            'cutoff' => $cutoff->toIso8601String(),
            'dry_run' => $dryRun,
        ];
    }

    public function retentionDays(): int
    {
        return max(1, (int) config('bliptrace.logs.retention_days', 14));
    }

    /** @return list<string> partitions created (or that would be, on a dry run) */
    public function ensurePartitions(?CarbonInterface $now = null, bool $dryRun = false): array
    {
        $month = CarbonImmutable::instance($now ?? now())->utc()->startOfMonth();
        $created = [];

        for ($i = 0; $i <= self::AHEAD_MONTHS; $i++) {
            $from = $month->addMonths($i);
            $name = self::partitionName($from);

            if (DB::selectOne('SELECT to_regclass(?) AS t', [$name])->t !== null) {
                continue;
            }

            if (! $dryRun) {
                $this->createPartition($name, $from, $from->addMonth());
            }
            $created[] = $name;
        }

        return $created;
    }

    /** @return list<string> partitions dropped (or that would be, on a dry run) */
    public function dropExpired(CarbonInterface $cutoff, bool $dryRun = false): array
    {
        $cutoff = CarbonImmutable::instance($cutoff)->utc();
        $dropped = [];

        foreach ($this->partitions() as $name) {
            if (! preg_match('/^'.self::TABLE.'_(\d{4})_(\d{2})$/', $name, $m)) {
                continue;
            }

            $end = CarbonImmutable::create((int) $m[1], (int) $m[2], 1, 0, 0, 0, 'UTC')->addMonth();
            if ($end->lessThanOrEqualTo($cutoff)) {
                Log::info('bliptrace logs: dropping expired partition', ['partition' => $name, 'dry_run' => $dryRun]);
                if (! $dryRun) {
                    DB::statement('DROP TABLE '.$name);
                }
                $dropped[] = $name;
            }
        }

        return $dropped;
    }

    /** Rows past retention that no partition drop took, deleted in primary-key batches. */
    public function deleteExpired(CarbonInterface $cutoff, bool $dryRun = false): int
    {
        $cutoff = CarbonImmutable::instance($cutoff)->utc()->toIso8601String();
        $expired = fn () => DB::table(self::TABLE)->where('logged_at', '<', $cutoff);

        if ($dryRun) {
            return $expired()->count();
        }

        $total = 0;
        do {
            // Keys first, then delete by them: ctid is not unique across partitions.
            $keys = $expired()->limit(self::BATCH)->get(['project_id', 'logged_at', 'uuid']);
            foreach ($keys->groupBy('project_id') as $projectId => $rows) {
                DB::table(self::TABLE)->where('project_id', $projectId)->whereIn('uuid', $rows->pluck('uuid'))->delete();
            }
            $total += $keys->count();
        } while ($keys->count() === self::BATCH);

        return $total;
    }

    public static function partitionName(CarbonInterface $month): string
    {
        return self::TABLE.'_'.$month->format('Y_m');
    }

    /** @return list<string> */
    private function partitions(): array
    {
        return array_map(static fn ($r) => (string) $r->name, DB::select(
            'SELECT c.relname AS name FROM pg_inherits i
             JOIN pg_class c ON c.oid = i.inhrelid
             WHERE i.inhparent = ?::regclass ORDER BY c.relname',
            [self::TABLE],
        ));
    }

    private function createPartition(string $name, CarbonImmutable $from, CarbonImmutable $to): void
    {
        $bounds = sprintf("FROM ('%s') TO ('%s')", $from->format('Y-m-d H:i:sP'), $to->format('Y-m-d H:i:sP'));
        $create = 'CREATE TABLE '.$name.' PARTITION OF '.self::TABLE.' FOR VALUES '.$bounds;
        $inRange = fn () => DB::table(self::TABLE.'_default')
            ->where('logged_at', '>=', $from->toIso8601String())
            ->where('logged_at', '<', $to->toIso8601String());

        if (! $inRange()->exists()) {
            DB::statement($create);

            return;
        }

        // Postgres refuses a new partition while the default holds rows in its range:
        // detach default, create, move those rows across, re-attach — atomically.
        DB::transaction(function () use ($name, $create, $inRange): void {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            DB::statement('ALTER TABLE '.self::TABLE.' DETACH PARTITION '.self::TABLE.'_default');
            DB::statement($create);
            DB::table($name)->insertUsing([], $inRange());
            $inRange()->delete();
            DB::statement('ALTER TABLE '.self::TABLE.' ATTACH PARTITION '.self::TABLE.'_default DEFAULT');
        });
    }
}
