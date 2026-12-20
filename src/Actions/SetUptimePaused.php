<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Enums\UptimeStatus;
use Bliptrace\Core\Models\UptimeMonitor;

/**
 * Pause a monitor (not checked, no alerts, e.g. during maintenance) or resume it.
 * Resuming starts over: status New, no failures counted, checked on the next sweep.
 */
class SetUptimePaused
{
    public function __invoke(UptimeMonitor $monitor, bool $paused): UptimeMonitor
    {
        if ($paused) {
            $monitor->forceFill(['status' => UptimeStatus::Paused, 'down_since' => null, 'consecutive_failures' => 0])->save();

            return $monitor;
        }

        if ($monitor->status === UptimeStatus::Paused) {
            $monitor->forceFill(['status' => UptimeStatus::New, 'consecutive_failures' => 0, 'next_check_at' => now()])->save();
        }

        return $monitor;
    }
}
