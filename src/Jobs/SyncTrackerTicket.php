<?php

declare(strict_types=1);

namespace Bliptrace\Core\Jobs;

use Bliptrace\Core\Enums\IssueStatus;
use Bliptrace\Core\Models\TrackerLink;
use Bliptrace\Core\Trackers\TrackerException;
use Bliptrace\Core\Trackers\TrackerRegistry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Push an issue's state to its linked ticket: resolved → close, otherwise → reopen.
 * Reads the issue's state when it runs, not when it was queued, and skips when the
 * ticket is already there, so retries and out-of-order jobs converge.
 */
class SyncTrackerTicket implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    public function __construct(public readonly int $linkId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function handle(TrackerRegistry $trackers): void
    {
        $link = TrackerLink::query()->with(['issue', 'connection'])->find($this->linkId);
        if ($link === null || ! $link->connection->enabled) {
            return;
        }

        $closed = $link->issue->status === IssueStatus::Resolved;
        if ($link->isClosed() === $closed) {
            return;
        }

        $trackers->for($link->connection->provider)->setClosed($link->connection, $link->external_id, $closed);

        $link->forceFill([
            'external_state' => $closed ? TrackerLink::CLOSED : TrackerLink::OPEN,
            'synced_at' => now(),
        ])->save();
    }

    public function failed(?Throwable $e): void
    {
        $link = TrackerLink::query()->with('connection')->find($this->linkId);
        $message = $e instanceof TrackerException ? $e->getMessage() : 'Could not update the linked ticket.';

        $link?->connection?->forceFill(['last_error' => mb_substr($message, 0, 500), 'last_error_at' => now()])->save();
    }
}
