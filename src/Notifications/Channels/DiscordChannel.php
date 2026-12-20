<?php

declare(strict_types=1);

namespace Bliptrace\Core\Notifications\Channels;

use Bliptrace\Core\Notifications\NotificationChannel;
use Illuminate\Support\Facades\Http;

/** Discord incoming webhook (Server Settings → Integrations → Webhooks). */
class DiscordChannel implements NotificationChannel
{
    /** Discord rejects `content` over 2000 characters. */
    private const MAX_CONTENT = 2000;

    public function send(array $payload): void
    {
        $url = $payload['target']['webhook'] ?? null;
        if (! is_string($url) || $url === '') {
            return;
        }

        Http::asJson()->post($url, [
            'username' => 'Bliptrace',
            'content' => mb_substr((string) ($payload['message'] ?? 'Bliptrace alert'), 0, self::MAX_CONTENT),
            // Never let an exception message ping @everyone or a role.
            'allowed_mentions' => ['parse' => []],
        ]);
    }
}
