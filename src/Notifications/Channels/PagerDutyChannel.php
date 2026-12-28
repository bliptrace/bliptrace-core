<?php

declare(strict_types=1);

namespace Bliptrace\Core\Notifications\Channels;

use Bliptrace\Core\Alerting\DeviceAlerter;
use Bliptrace\Core\Notifications\NotificationChannel;
use Illuminate\Support\Facades\Http;

/**
 * PagerDuty Events API v2. The target is a service's integration (routing) key. Alerts for
 * the same issue share a dedup key, so a spike or a regression updates one PagerDuty
 * incident instead of opening a new one each time.
 */
class PagerDutyChannel implements NotificationChannel
{
    public const ENDPOINT = 'https://events.pagerduty.com/v2/enqueue';

    /** PagerDuty caps the summary at 1024 characters. */
    private const MAX_SUMMARY = 1024;

    public function send(array $payload): void
    {
        $routingKey = $payload['target']['routing_key'] ?? null;
        if (! is_string($routingKey) || $routingKey === '') {
            return;
        }

        // shortcut: a group of devices is one incident and may return in parts, so "back" cannot
        // resolve it and must not open another; resolve by hand until devices get their own.
        if (($payload['event'] ?? null) === DeviceAlerter::RECOVERED) {
            return;
        }

        $issue = is_array($payload['issue'] ?? null) ? $payload['issue'] : [];
        $monitor = is_array($payload['monitor'] ?? null) ? $payload['monitor'] : [];
        $uuid = is_string($issue['uuid'] ?? null) ? $issue['uuid'] : null;
        $monitorUuid = is_string($monitor['uuid'] ?? null) ? $monitor['uuid'] : null;

        // A heartbeat outage is one incident: missed/failed trigger it, recovered resolves it.
        $dedupKey = match (true) {
            $monitorUuid !== null => 'bliptrace-heartbeat-'.$monitorUuid,
            $uuid !== null => 'bliptrace-issue-'.$uuid,
            default => null,
        };
        $resolve = $monitorUuid !== null && ($payload['event'] ?? null) === 'heartbeat_recovered';
        $details = $monitor !== [] ? $monitor : ($issue !== [] ? $issue : array_intersect_key($payload, ['count' => 1, 'devices' => 1]));

        Http::asJson()->post(self::ENDPOINT, array_filter([
            'routing_key' => $routingKey,
            'event_action' => $resolve ? 'resolve' : 'trigger',
            'dedup_key' => $dedupKey,
            'payload' => $resolve ? null : array_filter([
                'summary' => mb_substr((string) ($payload['message'] ?? 'Bliptrace alert'), 0, self::MAX_SUMMARY),
                'source' => 'bliptrace',
                'severity' => $monitor !== [] || isset($payload['devices']) ? 'error' : self::severity($issue['level'] ?? null),
                'component' => $monitor['name'] ?? $issue['type'] ?? null,
                'class' => $payload['event'] ?? null,
                'custom_details' => $details === [] ? null : $details,
            ], fn ($value) => $value !== null),
        ], fn ($value) => $value !== null));
    }

    /** Bliptrace levels onto PagerDuty's four severities. */
    public static function severity(mixed $level): string
    {
        return match ($level) {
            'fatal' => 'critical',
            'error' => 'error',
            'warning' => 'warning',
            default => 'info',
        };
    }
}
