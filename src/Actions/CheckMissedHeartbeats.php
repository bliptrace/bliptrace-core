<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Alerting\HeartbeatAlerter;
use Bliptrace\Core\Enums\HeartbeatStatus;
use Bliptrace\Core\Models\HeartbeatMonitor;
use Bliptrace\Core\StatusPages\MonitorHistory;

/**
 * Mark Up monitors Down once their next due time plus grace has passed, and alert
 * once per outage. New (never pinged) and paused monitors are not watched.
 */
class CheckMissedHeartbeats
{
    public function __construct(
        private readonly HeartbeatAlerter $alerter,
        private readonly MonitorHistory $history,
    ) {}

    /** @return int how many monitors went down */
    public function __invoke(): int
    {
        $down = 0;

        HeartbeatMonitor::query()
            ->where('status', HeartbeatStatus::Up->value)
            ->whereNotNull('next_due_at')
            ->where('next_due_at', '<', now())
            ->orderBy('id')
            ->chunkById(500, function ($monitors) use (&$down): void {
                foreach ($monitors as $monitor) {
                    $overdueAt = $monitor->overdueAt();
                    if ($overdueAt === null || $overdueAt->isFuture()) {
                        continue;
                    }

                    $monitor->forceFill(['status' => HeartbeatStatus::Down, 'down_since' => now()])->save();
                    $this->history->record($monitor, true);
                    $this->alerter->send($monitor, HeartbeatAlerter::MISSED);
                    $down++;
                }
            });

        return $down;
    }
}
