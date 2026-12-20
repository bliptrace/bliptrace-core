<?php

declare(strict_types=1);

namespace Bliptrace\Core\Alerting;

use Bliptrace\Core\Contracts\Notifier;
use Bliptrace\Core\Models\AlertRule;
use Bliptrace\Core\Models\UptimeMonitor;
use Throwable;

/**
 * Sends uptime events (down, recovered) to a project's enabled alert rules. Spike
 * rules are about issue volume and are skipped. One failing channel is reported and
 * skipped, so a broken webhook cannot stop the sweep.
 */
class UptimeAlerter
{
    public const DOWN = 'uptime_down';

    public const RECOVERED = 'uptime_recovered';

    public function __construct(private readonly Notifier $notifier) {}

    /** @return int how many rules were notified */
    public function send(UptimeMonitor $monitor, string $event): int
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
                        'url' => $monitor->url,
                        'last_status_code' => $monitor->last_status_code,
                        'last_error' => $monitor->last_error,
                    ],
                ]);
                $sent++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $sent;
    }

    private function message(UptimeMonitor $monitor, string $event): string
    {
        $reason = $monitor->last_error ?? ($monitor->last_status_code !== null ? 'HTTP '.$monitor->last_status_code : 'no response');

        return match ($event) {
            self::DOWN => sprintf('[Uptime down] %s (%s): %d failed checks in a row, last: %s', $monitor->name, $monitor->url, $monitor->consecutive_failures, $reason),
            self::RECOVERED => sprintf('[Uptime recovered] %s (%s) is responding again', $monitor->name, $monitor->url),
            default => sprintf('[%s] %s', $event, $monitor->name),
        };
    }
}
