<?php

declare(strict_types=1);

namespace Bliptrace\Core\StatusPages;

use Bliptrace\Core\Models\HeartbeatMonitor;
use Bliptrace\Core\Models\MonitorDailyStat;
use Bliptrace\Core\Models\UptimeMonitor;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Counts checks (uptime) and pings or misses (heartbeat) per monitor per UTC day.
 * One small row per monitor per day replaces a row per check.
 *
 * Increments first and inserts only when there is no row yet. The day is matched
 * with whereDate because SQLite stores a date cast with a time part, so an
 * equality match would miss the row and insert a duplicate.
 */
final class MonitorHistory
{
    public function record(UptimeMonitor|HeartbeatMonitor $monitor, bool $failed): void
    {
        $column = $monitor instanceof UptimeMonitor ? 'uptime_monitor_id' : 'heartbeat_monitor_id';
        $day = now('UTC')->toDateString();
        $counts = ['checks' => 1, 'failures' => $failed ? 1 : 0];

        if ($this->increment($column, $monitor->id, $day, $counts) > 0) {
            return;
        }

        try {
            MonitorDailyStat::create([$column => $monitor->id, 'day' => $day] + $counts);
        } catch (UniqueConstraintViolationException) {
            // Another worker created today's row between our increment and insert.
            $this->increment($column, $monitor->id, $day, $counts);
        }
    }

    /** @param  array{checks: int, failures: int}  $counts */
    private function increment(string $column, int $id, string $day, array $counts): int
    {
        return MonitorDailyStat::query()
            ->where($column, $id)
            ->whereDate('day', $day)
            ->toBase()
            ->incrementEach($counts, ['updated_at' => now()]);
    }
}
