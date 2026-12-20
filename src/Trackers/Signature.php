<?php

declare(strict_types=1);

namespace Bliptrace\Core\Trackers;

/** `sha256=<hex hmac>` header check shared by the GitHub and Jira webhooks. */
final class Signature
{
    public static function sign(string $secret, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $body, $secret);
    }

    public static function valid(string $secret, string $body, ?string $header): bool
    {
        if ($secret === '' || $header === null || $header === '') {
            return false;
        }

        return hash_equals(self::sign($secret, $body), trim($header));
    }
}
