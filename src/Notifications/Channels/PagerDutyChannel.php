<?php

declare(strict_types=1);

namespace Bliptrace\Core\Notifications\Channels;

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

        $issue = is_array($payload['issue'] ?? null) ? $payload['issue'] : [];
        $uuid = is_string($issue['uuid'] ?? null) ? $issue['uuid'] : null;

        Http::asJson()->post(self::ENDPOINT, array_filter([
            'routing_key' => $routingKey,
            'event_action' => 'trigger',
            'dedup_key' => $uuid === null ? null : 'bliptrace-issue-'.$uuid,
            'payload' => array_filter([
                'summary' => mb_substr((string) ($payload['message'] ?? 'Bliptrace alert'), 0, self::MAX_SUMMARY),
                'source' => 'bliptrace',
                'severity' => self::severity($issue['level'] ?? null),
                'component' => $issue['type'] ?? null,
                'class' => $payload['event'] ?? null,
                'custom_details' => $issue === [] ? null : $issue,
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
