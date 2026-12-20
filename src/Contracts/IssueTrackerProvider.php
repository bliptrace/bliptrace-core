<?php

declare(strict_types=1);

namespace Bliptrace\Core\Contracts;

use Bliptrace\Core\Models\TrackerConnection;
use Bliptrace\Core\Trackers\TrackerTicket;
use Bliptrace\Core\Trackers\TrackerWebhook;

/**
 * One external issue tracker (GitHub Issues, Jira Cloud, Linear). Drivers talk HTTP; they
 * never see unscrubbed data: callers pass a title and body already through the
 * Scrubber. Every failure is a TrackerException with a message safe to show a user.
 */
interface IssueTrackerProvider
{
    /** Check the credentials and settings reach the target repository / project. */
    public function test(TrackerConnection $connection): void;

    public function createTicket(TrackerConnection $connection, string $title, string $body): TrackerTicket;

    /** Close (true) or reopen (false) the ticket. */
    public function setClosed(TrackerConnection $connection, string $externalId, bool $closed): void;

    /** Whether the raw body carries a valid signature made with the connection's webhook secret. */
    public function verifyWebhook(TrackerConnection $connection, array $headers, string $body): bool;

    /**
     * Read a verified delivery. Null when it is not an open/close change to a ticket
     * in this connection's repository or project (those are acknowledged and ignored).
     *
     * @param  array<string,string>  $headers  lower-cased header names
     */
    public function parseWebhook(TrackerConnection $connection, array $headers, string $body): ?TrackerWebhook;
}
