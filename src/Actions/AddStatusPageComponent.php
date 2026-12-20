<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Models\HeartbeatMonitor;
use Bliptrace\Core\Models\StatusPage;
use Bliptrace\Core\Models\StatusPageComponent;
use Bliptrace\Core\Models\UptimeMonitor;
use InvalidArgumentException;

/**
 * Show a monitor on a status page. The monitor must belong to the page's project,
 * and a monitor appears at most once per page.
 */
class AddStatusPageComponent
{
    public const MAX_NAME = 120;

    /** @throws InvalidArgumentException */
    public function __invoke(StatusPage $page, UptimeMonitor|HeartbeatMonitor $monitor, ?string $name = null): StatusPageComponent
    {
        if ($monitor->project_id !== $page->project_id) {
            throw new InvalidArgumentException('That monitor belongs to another project.');
        }

        $column = $monitor instanceof UptimeMonitor ? 'uptime_monitor_id' : 'heartbeat_monitor_id';

        if ($page->components()->where($column, $monitor->id)->exists()) {
            throw new InvalidArgumentException('That monitor is already on this status page.');
        }

        if ($page->components()->count() >= StatusPage::MAX_COMPONENTS) {
            throw new InvalidArgumentException('A status page can show at most '.StatusPage::MAX_COMPONENTS.' components.');
        }

        $name = trim($name ?? '');
        $name = $name === '' ? $monitor->name : $name;

        if (mb_strlen($name) > self::MAX_NAME) {
            throw new InvalidArgumentException('A component name can be at most '.self::MAX_NAME.' characters.');
        }

        return $page->components()->create([
            'name' => $name,
            $column => $monitor->id,
            'sort_order' => (int) $page->components()->max('sort_order') + 1,
        ]);
    }
}
