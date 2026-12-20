<?php

declare(strict_types=1);

namespace Bliptrace\Core\Alerting;

use Bliptrace\Core\Contracts\Notifier;
use Bliptrace\Core\Models\AlertRule;
use Bliptrace\Core\Models\HeartbeatMonitor;
use Throwable;

/**
 * Sends heartbeat events (missed, failed, recovered) to a project's enabled alert
 * rules. Spike rules (those with a threshold) are about issue volume and are skipped;
 * level / environment / release filters do not apply to a heartbeat.
 *
 * One failing channel is reported and skipped, so a broken webhook cannot stop the
 * scheduled sweep from alerting on the remaining monitors.
 */
class HeartbeatAlerter
{
    public const MISSED = 'heartbeat_missed';

    public const FAILED = 'heartbeat_failed';

    public const RECOVERED = 'heartbeat_recovered';

    public function __construct(private readonly Notifier $notifier) {}

    /** @return int how many rules were notified */
    public function send(HeartbeatMonitor $monitor, string $event): int
    {
        $rules = AlertRule::query()
            ->where('project_id', $monitor->project_id)
            ->where('enabled', true)
            ->get()
            ->reject(fn (AlertRule $rule): bool => AlertConditions::fromArray(
                is_array($rule->conditions) ? $rule->conditions : null,
            )->isSpike());

        $sent = 0;

        foreach ($rules as $rule) {
            try {
                $this->notifier->notify($rule->channel, [
                    'event' => $event,
                    'message' => $this->message($monitor, $event),
                    'target' => $rule->target,
                    'monitor' => [
                        'uuid' => $monitor->uuid,
                        'name' => $monitor->name,
                        'last_ping_at' => $monitor->last_ping_at?->toIso8601String(),
                    ],
                ]);
                $sent++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $sent;
    }

    private function message(HeartbeatMonitor $monitor, string $event): string
    {
        $last = $monitor->last_ping_at?->toIso8601String() ?? 'never';

        return match ($event) {
            self::MISSED => sprintf('[Heartbeat missed] %s: no ping within %d min + %d min grace (last ping %s)', $monitor->name, $monitor->interval_minutes, $monitor->grace_minutes, $last),
            self::FAILED => sprintf('[Heartbeat failed] %s reported a failed run', $monitor->name),
            self::RECOVERED => sprintf('[Heartbeat recovered] %s is pinging again', $monitor->name),
            default => sprintf('[%s] %s', $event, $monitor->name),
        };
    }
}
