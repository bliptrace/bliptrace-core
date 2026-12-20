<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Enums\IssueStatus;
use Bliptrace\Core\Models\Issue;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Mute an issue until a time, until it occurs N more times, or whichever comes
 * first. `bliptrace:issues:wake` reopens it when either condition is met.
 * With neither condition it is a plain mute, the same as SetIssueStatus(Muted).
 */
class SnoozeIssue
{
    public function __invoke(Issue $issue, ?CarbonInterface $until = null, ?int $occurrences = null): Issue
    {
        if ($until !== null && $until->isPast()) {
            throw new InvalidArgumentException('A snooze must end in the future.');
        }

        if ($occurrences !== null && $occurrences < 1) {
            throw new InvalidArgumentException('A snooze occurrence threshold must be at least 1.');
        }

        $issue->forceFill([
            'status' => IssueStatus::Muted,
            'resolved_at' => null,
            'snoozed_until' => $until,
            'snooze_threshold' => $occurrences,
            'snooze_baseline' => $occurrences === null ? null : $issue->occurrences_count,
        ])->save();

        return $issue->refresh();
    }
}
