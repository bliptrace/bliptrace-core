<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Enums\IssueStatus;
use Bliptrace\Core\Models\TrackerConnection;
use Bliptrace\Core\Models\TrackerEvent;
use Bliptrace\Core\Models\TrackerLink;
use Bliptrace\Core\Trackers\InvalidWebhookSignature;
use Bliptrace\Core\Trackers\TrackerRegistry;
use Bliptrace\Core\Trackers\TrackerSync;

/**
 * Apply an inbound GitHub/Jira webhook: verify the HMAC, record the delivery once in
 * the ledger, then mirror the ticket's state onto the linked issue (closed → resolved,
 * reopened → open). Only links of THIS connection are looked up, so a delivery can
 * never touch another project's issues. Changes made here are not pushed back out.
 *
 * Outcomes: ignored | duplicate | unlinked | unchanged | resolved | reopened | disabled.
 */
class HandleTrackerWebhook
{
    public function __construct(
        private readonly TrackerRegistry $trackers,
        private readonly SetIssueStatus $setStatus,
    ) {}

    /**
     * @param  array<string,string>  $headers  lower-cased header names
     *
     * @throws InvalidWebhookSignature
     */
    public function __invoke(TrackerConnection $connection, array $headers, string $body): string
    {
        $driver = $this->trackers->for($connection->provider);

        if (! $driver->verifyWebhook($connection, $headers, $body)) {
            throw new InvalidWebhookSignature('Invalid tracker webhook signature.');
        }

        if (! $connection->enabled) {
            return 'disabled';
        }

        $webhook = $driver->parseWebhook($connection, $headers, $body);
        if ($webhook === null) {
            return 'ignored';
        }

        $recorded = TrackerEvent::query()->insertOrIgnore([
            'tracker_connection_id' => $connection->id,
            'delivery_id' => mb_substr($webhook->deliveryId, 0, 255),
            'event' => $webhook->event,
            'outcome' => 'received',
            'received_at' => now(),
        ]);
        if ($recorded === 0) {
            return 'duplicate';
        }

        $outcome = $this->apply($connection, $webhook->externalId, $webhook->closed);

        TrackerEvent::query()
            ->where('tracker_connection_id', $connection->id)
            ->where('delivery_id', mb_substr($webhook->deliveryId, 0, 255))
            ->update(['outcome' => $outcome]);

        return $outcome;
    }

    private function apply(TrackerConnection $connection, string $externalId, bool $closed): string
    {
        $link = TrackerLink::query()
            ->where('tracker_connection_id', $connection->id)
            ->where('external_id', $externalId)
            ->with('issue')
            ->first();

        if ($link === null) {
            return 'unlinked';
        }

        $link->forceFill([
            'external_state' => $closed ? TrackerLink::CLOSED : TrackerLink::OPEN,
            'synced_at' => now(),
        ])->save();

        $issue = $link->issue;
        $target = match (true) {
            $closed && $issue->status !== IssueStatus::Resolved => IssueStatus::Resolved,
            ! $closed && $issue->status === IssueStatus::Resolved => IssueStatus::Open,
            default => null,
        };

        if ($target === null) {
            return 'unchanged';
        }

        TrackerSync::inbound(fn () => ($this->setStatus)($issue, $target));

        return $target === IssueStatus::Resolved ? 'resolved' : 'reopened';
    }
}
