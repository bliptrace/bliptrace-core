<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Alerting\AlertDispatcher;
use Bliptrace\Core\Contracts\Fingerprinter;
use Bliptrace\Core\Contracts\IssueStore;
use Bliptrace\Core\Contracts\OccurrenceWriter;
use Bliptrace\Core\Contracts\Scrubber;
use Bliptrace\Core\Grouping\GroupingRuleMatcher;
use Bliptrace\Core\Models\GroupingRule;
use Bliptrace\Core\Models\Issue;
use Bliptrace\Core\Trackers\AutoCreateTrackerTickets;
use Carbon\CarbonImmutable;

/**
 * Invokable Action: scrub → fingerprint → grouping rules → upsert issue (PG) → record
 * occurrence → dispatch alerts. This is the building block the app uses and the Go api
 * mirrors. Keeps the whole capture pipeline single-sourced in core. Returns null when a
 * grouping rule says to ignore the occurrence (nothing is stored).
 */
class RecordOccurrence
{
    public function __construct(
        private readonly Scrubber $scrubber,
        private readonly Fingerprinter $fingerprinter,
        private readonly IssueStore $issues,
        private readonly OccurrenceWriter $occurrences,
        private readonly AlertDispatcher $alerts,
        private readonly GroupingRuleMatcher $grouping,
        private readonly AutoCreateTrackerTickets $autoTickets,
    ) {}

    /** @param array<string,mixed> $envelope */
    public function __invoke(int $projectId, array $envelope): ?Issue
    {
        $envelope = $this->scrubber->scrub($envelope);
        $fingerprint = $this->fingerprinter->fingerprint($projectId, $envelope);

        $rules = GroupingRule::query()->where('project_id', $projectId)->where('enabled', true)
            ->orderBy('position')->orderBy('id')->get();
        $rule = $this->grouping->firstMatch($rules, $envelope);
        if ($rule !== null) {
            $fingerprint = $this->grouping->fingerprint($rule, $projectId, $fingerprint, $envelope);
            if ($fingerprint === null) {
                return null;
            }
        }

        $exception = $envelope['exception'] ?? [];
        $issue = $this->issues->upsert($projectId, $fingerprint, [
            'type' => $exception['type'] ?? 'Error',
            'message' => $exception['message'] ?? null,
            'level' => $envelope['level'] ?? 'error',
            'environment' => $envelope['environment'] ?? null,
            'release' => $envelope['release'] ?? null,
            'occurred_at' => $envelope['occurred_at'] ?? null,
        ]);

        $this->occurrences->record([
            'project_id' => $projectId,
            'issue_uuid' => $issue->uuid,
            'fingerprint' => $fingerprint,
            'event_id' => $envelope['event_id'] ?? '',
            'level' => $envelope['level'] ?? 'error',
            'environment' => $envelope['environment'] ?? '',
            'release' => $envelope['release'] ?? '',
            'message' => $exception['message'] ?? '',
            'occurred_at' => CarbonImmutable::parse($envelope['occurred_at'] ?? 'now')->utc()->format('Y-m-d H:i:s.v\\Z'),
            'payload' => $envelope,
        ]);

        $this->alerts->dispatchFor(
            $issue,
            $issue->wasRecentlyCreated,
            $issue->justRegressed,
        );

        if ($issue->wasRecentlyCreated) {
            ($this->autoTickets)($issue);
        }

        return $issue;
    }
}
