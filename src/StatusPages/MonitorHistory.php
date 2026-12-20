<?php

declare(strict_types=1);

namespace Bliptrace\Core\StatusPages;

use Bliptrace\Core\Models\HeartbeatMonitor;
use Bliptrace\Core\Models\MonitorDailyStat;
use Bliptrace\Core\Models\UptimeMonitor;

/**
 * Counts checks (uptime) and pings or misses (heartbeat) per monitor per UTC day.
 * One small row per monitor per day replaces a row per check.
 */
final class MonitorHistory
{
    public function record(UptimeMonitor|HeartbeatMonitor $monitor, bool $failed): void
    {
        $column = $monitor instanceof UptimeMonitor ? 'uptime_monitor_id' : 'heartbeat_monitor_id';

        $stat = MonitorDailyStat::query()->firstOrCreate([
            $column => $monitor->id,
            'day' => now('UTC')->toDateString(),
        ]);

        MonitorDailyStat::query()->whereKey($stat->id)->incrementEach([
            'checks' => 1,
            'failures' => $failed ? 1 : 0,
        ]);
    }
}
