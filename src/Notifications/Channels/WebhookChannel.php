<?php

declare(strict_types=1);

namespace Bliptrace\Core\Notifications\Channels;

use Bliptrace\Core\Notifications\NotificationChannel;
use Illuminate\Support\Facades\Http;

class WebhookChannel implements NotificationChannel
{
    public function send(array $payload): void
    {
        $url = $payload['target']['url'] ?? $payload['target'] ?? null;
        if (! is_string($url) || $url === '') {
            return;
        }

        Http::asJson()->post($url, array_filter([
            'event' => $payload['event'] ?? 'alert',
            'issue' => $payload['issue'] ?? [],
            'monitor' => $payload['monitor'] ?? null,
            ...array_intersect_key($payload, ['count' => 1, 'devices' => 1]),
            'message' => $payload['message'] ?? '',
        ], fn ($value) => $value !== null));
    }
}
