<?php

declare(strict_types=1);

namespace Bliptrace\Core\Alerting;

use Bliptrace\Core\Contracts\Notifier;
use Bliptrace\Core\Enums\DeviceStatus;
use Bliptrace\Core\Models\AlertRule;
use Bliptrace\Core\Models\Device;
use Throwable;

/**
 * Sends one message for all of a project's devices that changed in the same check, to its
 * enabled alert rules (spike rules are about issue volume and are skipped).
 */
class DeviceAlerter
{
    public const SILENT = 'devices_silent';

    public const RECOVERED = 'devices_recovered';

    private const NAMED = 10;

    public function __construct(private readonly Notifier $notifier) {}

    /**
     * @param  non-empty-list<Device>  $devices
     * @return int how many rules were notified
     */
    public function send(int $projectId, string $event, array $devices): int
    {
        $rules = AlertRule::query()
            ->where('project_id', $projectId)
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
                    'message' => $this->message($event, $devices),
                    'target' => $rule->target,
                    'count' => count($devices),
                    'devices' => array_map(fn (Device $d): array => [
                        'uuid' => $d->uuid,
                        'id' => $d->external_id,
                        'group' => $d->group,
                        'status' => $d->status->value,
                        'last_seen_at' => $d->lastSeenAt()?->toIso8601String(),
                    ], array_slice($devices, 0, self::NAMED)),
                ]);
                $sent++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $sent;
    }

    /** @param  non-empty-list<Device>  $devices */
    private function message(string $event, array $devices): string
    {
        $n = count($devices);
        $noun = $n === 1 ? 'device' : 'devices';
        $groups = array_values(array_unique(array_map(fn (Device $d): string => $d->group, $devices)));
        $where = count($groups) === 1 && $groups[0] !== '' ? "{$groups[0]}: " : '';

        $names = implode(', ', array_map(
            fn (Device $d): string => $d->label().($d->status === DeviceStatus::AppStopped ? ' (app stopped, device on)' : ''),
            array_slice($devices, 0, self::NAMED),
        ));
        if ($n > self::NAMED) {
            $names .= ' and '.($n - self::NAMED).' more';
        }

        return $event === self::RECOVERED
            ? "[Devices back] {$where}{$n} {$noun} reporting again: {$names}"
            : "[Devices not reporting] {$where}{$n} {$noun} stopped reporting: {$names}";
    }
}
