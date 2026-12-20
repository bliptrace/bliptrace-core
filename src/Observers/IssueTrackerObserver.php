<?php

declare(strict_types=1);

namespace Bliptrace\Core\Observers;

use Bliptrace\Core\Enums\IssueStatus;
use Bliptrace\Core\Jobs\SyncTrackerTicket;
use Bliptrace\Core\Models\Issue;
use Bliptrace\Core\Models\TrackerLink;
use Bliptrace\Core\Trackers\TrackerSync;

/**
 * Outbound half of two-way sync: when an issue is resolved its linked tickets are
 * closed; when a resolved issue reopens (by hand or by regression) they reopen.
 * Muting a resolved issue does not reopen its ticket. Changes that came in from a
 * tracker webhook are not echoed back.
 */
class IssueTrackerObserver
{
    public function updated(Issue $issue): void
    {
        if (! $issue->wasChanged('status') || TrackerSync::applyingInbound()) {
            return;
        }

        $before = $issue->getOriginal('status');
        $before = $before instanceof IssueStatus ? $before : IssueStatus::tryFrom((string) $before);
        $after = $issue->status;

        $close = $after === IssueStatus::Resolved;
        $reopen = $before === IssueStatus::Resolved && in_array($after, [IssueStatus::Open, IssueStatus::Acknowledged], true);

        if (! $close && ! $reopen) {
            return;
        }

        TrackerLink::query()
            ->where('issue_id', $issue->id)
            ->where('external_state', $close ? TrackerLink::OPEN : TrackerLink::CLOSED)
            ->pluck('id')
            ->each(fn (int $id) => SyncTrackerTicket::dispatch($id)->afterCommit());
    }
}
