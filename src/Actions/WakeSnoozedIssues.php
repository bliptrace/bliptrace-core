<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Enums\IssueStatus;
use Bliptrace\Core\Models\Issue;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reopen snoozed issues whose time has passed or that have occurred at least
 * snooze_threshold times since they were snoozed. Runs on the scheduler, so it
 * works whichever writer (Go ingest or PHP) bumped occurrences_count.
 */
class WakeSnoozedIssues
{
    /** @return int how many issues were reopened */
    public function __invoke(): int
    {
        $woken = 0;

        Issue::query()
            ->where('status', IssueStatus::Muted->value)
            ->where(function (Builder $query): void {
                $query->where('snoozed_until', '<=', now())
                    ->orWhereNotNull('snooze_threshold');
            })
            ->orderBy('id')
            ->chunkById(500, function ($issues) use (&$woken): void {
                foreach ($issues as $issue) {
                    if (! $this->due($issue)) {
                        continue;
                    }

                    $issue->forceFill([
                        'status' => IssueStatus::Open,
                        'snoozed_until' => null,
                        'snooze_threshold' => null,
                        'snooze_baseline' => null,
                    ])->save();

                    $woken++;
                }
            });

        return $woken;
    }

    private function due(Issue $issue): bool
    {
        if ($issue->snoozed_until !== null && $issue->snoozed_until->lte(now())) {
            return true;
        }

        return $issue->snooze_threshold !== null
            && $issue->occurrences_count - (int) $issue->snooze_baseline >= $issue->snooze_threshold;
    }
}
