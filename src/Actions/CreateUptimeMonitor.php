<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Models\Project;
use Bliptrace\Core\Models\UptimeMonitor;
use Bliptrace\Core\Uptime\UptimeMonitorAttributes;

/** Create an uptime monitor; its first check runs on the next sweep. */
class CreateUptimeMonitor
{
    public function __construct(private readonly UptimeMonitorAttributes $attributes) {}

    /**
     * @param  array{name: string, url: string, method?: string, expected_status?: int|null, interval_minutes: int, timeout_seconds?: int, failure_threshold?: int}  $attributes
     *
     * @throws \InvalidArgumentException (UnsafeUrlException for a refused URL)
     */
    public function __invoke(Project $project, array $attributes): UptimeMonitor
    {
        return UptimeMonitor::create(['project_id' => $project->id] + $this->attributes->validate($attributes));
    }
}
