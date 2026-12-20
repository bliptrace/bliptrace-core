<?php

declare(strict_types=1);

namespace Bliptrace\Core\Notifications\Channels;

use Bliptrace\Core\Notifications\NotificationChannel;
use Illuminate\Support\Facades\Http;

/**
 * Microsoft Teams through a Workflows (Power Automate) "post to a channel when a webhook
 * request is received" URL. Office 365 connectors are retired, so this sends the Adaptive
 * Card message shape Workflows expects.
 */
class TeamsChannel implements NotificationChannel
{
    public function send(array $payload): void
    {
        $url = $payload['target']['webhook'] ?? null;
        if (! is_string($url) || $url === '') {
            return;
        }

        $issue = is_array($payload['issue'] ?? null) ? $payload['issue'] : [];
        $facts = array_values(array_filter([
            isset($issue['level']) ? ['title' => 'Level', 'value' => (string) $issue['level']] : null,
            isset($issue['environment']) ? ['title' => 'Environment', 'value' => (string) $issue['environment']] : null,
        ]));

        Http::asJson()->post($url, [
            'type' => 'message',
            'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'content' => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type' => 'AdaptiveCard',
                    'version' => '1.4',
                    'body' => [
                        ['type' => 'TextBlock', 'text' => 'Bliptrace alert', 'weight' => 'Bolder', 'size' => 'Medium'],
                        ['type' => 'TextBlock', 'text' => (string) ($payload['message'] ?? ''), 'wrap' => true],
                        ...($facts === [] ? [] : [['type' => 'FactSet', 'facts' => $facts]]),
                    ],
                ],
            ]],
        ]);
    }
}
