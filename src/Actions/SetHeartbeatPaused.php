<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Enums\HeartbeatStatus;
use Bliptrace\Core\Models\HeartbeatMonitor;

/**
 * Pause a monitor (no alerts, e.g. during maintenance) or resume it. Resuming starts
 * a fresh interval from now, so a long pause does not fire a missed alert at once.
 */
class SetHeartbeatPaused
{
    public function __invoke(HeartbeatMonitor $monitor, bool $paused): HeartbeatMonitor
    {
        if ($paused) {
            $monitor->forceFill(['status' => HeartbeatStatus::Paused, 'down_since' => null])->save();

            return $monitor;
        }

        if ($monitor->status !== HeartbeatStatus::Paused) {
            return $monitor;
        }

        $monitor->forceFill($monitor->last_ping_at === null
            ? ['status' => HeartbeatStatus::New, 'next_due_at' => null]
            : ['status' => HeartbeatStatus::Up, 'next_due_at' => now()->addMinutes($monitor->interval_minutes)])
            ->save();

        return $monitor;
    }
}
