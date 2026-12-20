<?php

declare(strict_types=1);

namespace Bliptrace\Core\Trackers;

use Bliptrace\Core\Alerting\AlertConditions;
use Bliptrace\Core\Jobs\CreateTrackerTicketJob;
use Bliptrace\Core\Models\Issue;
use Bliptrace\Core\Models\TrackerConnection;
use Closure;

/**
 * For a brand-new issue, queue a ticket on every enabled connection that has
 * auto-create on and whose filter (same shape as alert rule filters: levels,
 * environments, releases) matches. The app sets the issue URL builder so the
 * ticket links back to the dashboard.
 */
class AutoCreateTrackerTickets
{
    /** @var (Closure(Issue):string)|null */
    private static ?Closure $issueUrl = null;

    /** @param  (Closure(Issue):string)|null  $builder */
    public static function linkIssuesWith(?Closure $builder): void
    {
        self::$issueUrl = $builder;
    }

    public function __invoke(Issue $issue): int
    {
        $connections = TrackerConnection::query()
            ->where('project_id', $issue->project_id)
            ->where('enabled', true)
            ->where('auto_create', true)
            ->get();

        $queued = 0;
        foreach ($connections as $connection) {
            if (! AlertConditions::fromArray($connection->auto_create_filter)->matches($issue)) {
                continue;
            }

            CreateTrackerTicketJob::dispatch($issue->id, $connection->id, self::$issueUrl ? (self::$issueUrl)($issue) : null)->afterCommit();
            $queued++;
        }

        return $queued;
    }
}
