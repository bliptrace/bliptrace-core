<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Models\UptimeMonitor;
use Bliptrace\Core\Uptime\UptimeMonitorAttributes;

/**
 * Update an uptime monitor. A changed URL or method is checked on the next sweep;
 * a changed interval moves the next check to last check + new interval.
 */
class UpdateUptimeMonitor
{
    public function __construct(private readonly UptimeMonitorAttributes $attributes) {}

    /**
     * @param  array{name: string, url: string, method?: string, expected_status?: int|null, interval_minutes: int, timeout_seconds?: int, failure_threshold?: int}  $attributes
     *
     * @throws \InvalidArgumentException (UnsafeUrlException for a refused URL)
     */
    public function __invoke(UptimeMonitor $monitor, array $attributes): UptimeMonitor
    {
        $monitor->fill($this->attributes->validate($attributes));

        if ($monitor->isDirty(['url', 'method'])) {
            $monitor->next_check_at = now();
        } elseif ($monitor->isDirty('interval_minutes') && $monitor->last_checked_at !== null) {
            $monitor->next_check_at = $monitor->last_checked_at->copy()->addMinutes($monitor->interval_minutes);
        }

        $monitor->save();

        return $monitor;
    }
}
