<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Models\HeartbeatMonitor;

/** Replace a monitor's ping token; the old ping URL stops working at once. */
class RotateHeartbeatToken
{
    public function __invoke(HeartbeatMonitor $monitor): HeartbeatMonitor
    {
        $monitor->forceFill(['token' => HeartbeatMonitor::newToken()])->save();

        return $monitor;
    }
}
