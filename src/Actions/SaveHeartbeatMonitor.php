<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Models\HeartbeatMonitor;
use Bliptrace\Core\Models\Project;
use InvalidArgumentException;

/**
 * Create or update a heartbeat monitor. Changing the interval of a monitor that has
 * already been pinged moves its next due time to last ping + new interval.
 */
class SaveHeartbeatMonitor
{
    public const MAX_NAME = 120;

    /**
     * @param  array{name: string, interval_minutes: int, grace_minutes?: int}  $attributes
     */
    public function __invoke(Project $project, array $attributes, ?HeartbeatMonitor $monitor = null): HeartbeatMonitor
    {
        $name = trim($attributes['name']);
        $interval = (int) $attributes['interval_minutes'];
        $grace = (int) ($attributes['grace_minutes'] ?? 5);

        if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
            throw new InvalidArgumentException('A monitor needs a name of 1 to '.self::MAX_NAME.' characters.');
        }

        if ($interval < 1 || $interval > HeartbeatMonitor::MAX_MINUTES) {
            throw new InvalidArgumentException('The interval must be between 1 minute and one year.');
        }

        if ($grace < 0 || $grace > HeartbeatMonitor::MAX_MINUTES) {
            throw new InvalidArgumentException('The grace period must be between 0 minutes and one year.');
        }

        if ($monitor !== null && $monitor->project_id !== $project->id) {
            throw new InvalidArgumentException('That monitor belongs to another project.');
        }

        $monitor ??= new HeartbeatMonitor(['project_id' => $project->id]);
        $monitor->fill(['name' => $name, 'interval_minutes' => $interval, 'grace_minutes' => $grace]);

        if ($monitor->last_ping_at !== null) {
            $monitor->next_due_at = $monitor->last_ping_at->copy()->addMinutes($interval);
        }

        $monitor->save();

        return $monitor;
    }
}
