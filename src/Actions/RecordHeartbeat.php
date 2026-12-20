<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Alerting\HeartbeatAlerter;
use Bliptrace\Core\Enums\HeartbeatStatus;
use Bliptrace\Core\Models\HeartbeatMonitor;
use Bliptrace\Core\StatusPages\MonitorHistory;

/**
 * Handle a ping from a scheduled job. A success ping marks the monitor Up and sets
 * its next due time; a failure ping marks it Down and alerts at once. A ping also
 * resumes a paused monitor. Returns null for an unknown token, so the public endpoint
 * answers the same way for wrong and right tokens apart from the status code.
 */
class RecordHeartbeat
{
    public function __construct(
        private readonly HeartbeatAlerter $alerter,
        private readonly MonitorHistory $history,
    ) {}

    public function __invoke(string $token, bool $failed = false): ?HeartbeatMonitor
    {
        $token = trim($token);
        if ($token === '' || strlen($token) > 64) {
            return null;
        }

        $monitor = HeartbeatMonitor::query()->where('token', $token)->first();
        if ($monitor === null) {
            return null;
        }

        $wasDown = $monitor->status === HeartbeatStatus::Down;
        $monitor->last_ping_at = now();
        $monitor->next_due_at = now()->addMinutes($monitor->interval_minutes);

        if ($failed) {
            $monitor->status = HeartbeatStatus::Down;
            $monitor->down_since ??= now();
            $monitor->save();
            $this->history->record($monitor, true);

            if (! $wasDown) {
                $this->alerter->send($monitor, HeartbeatAlerter::FAILED);
            }

            return $monitor;
        }

        $monitor->status = HeartbeatStatus::Up;
        $monitor->down_since = null;
        $monitor->save();
        $this->history->record($monitor, false);

        if ($wasDown) {
            $this->alerter->send($monitor, HeartbeatAlerter::RECOVERED);
        }

        return $monitor;
    }
}
