<?php

declare(strict_types=1);

namespace Bliptrace\Core\Trackers;

use Bliptrace\Core\Contracts\IssueTrackerProvider;
use Bliptrace\Core\Models\TrackerConnection;

/**
 * In-memory tracker for tests: records every call, signs webhooks with the same
 * `sha256=` HMAC as the real drivers, and reads a minimal JSON payload:
 * {"delivery":"…","ticket":"…","closed":true}.
 */
class ArrayIssueTracker implements IssueTrackerProvider
{
    /** @var list<array{title:string,body:string,external_id:string}> */
    public array $created = [];

    /** @var list<array{external_id:string,closed:bool}> */
    public array $stateChanges = [];

    public ?string $failWith = null;

    private int $next = 1;

    public function test(TrackerConnection $connection): void
    {
        $this->maybeFail();
    }

    public function createTicket(TrackerConnection $connection, string $title, string $body): TrackerTicket
    {
        $this->maybeFail();
        $id = (string) $this->next++;
        $this->created[] = ['title' => $title, 'body' => $body, 'external_id' => $id];

        return new TrackerTicket($id, 'https://tracker.test/'.$id);
    }

    public function setClosed(TrackerConnection $connection, string $externalId, bool $closed): void
    {
        $this->maybeFail();
        $this->stateChanges[] = ['external_id' => $externalId, 'closed' => $closed];
    }

    public function verifyWebhook(TrackerConnection $connection, array $headers, string $body): bool
    {
        return Signature::valid($connection->webhook_secret, $body, $headers['x-hub-signature-256'] ?? null);
    }

    public function parseWebhook(TrackerConnection $connection, array $headers, string $body): ?TrackerWebhook
    {
        $payload = json_decode($body, true);
        if (! is_array($payload) || ! isset($payload['ticket'], $payload['delivery'])) {
            return null;
        }

        return new TrackerWebhook((string) $payload['delivery'], 'test', (string) $payload['ticket'], (bool) ($payload['closed'] ?? false));
    }

    private function maybeFail(): void
    {
        if ($this->failWith !== null) {
            throw new TrackerException($this->failWith);
        }
    }
}
