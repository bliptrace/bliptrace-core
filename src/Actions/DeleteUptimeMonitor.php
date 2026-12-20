<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Models\UptimeMonitor;

class DeleteUptimeMonitor
{
    public function __invoke(UptimeMonitor $monitor): void
    {
        $monitor->delete();
    }
}
