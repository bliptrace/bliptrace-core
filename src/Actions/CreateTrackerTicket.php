<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Contracts\Scrubber;
use Bliptrace\Core\Models\Issue;
use Bliptrace\Core\Models\TrackerConnection;
use Bliptrace\Core\Models\TrackerLink;
use Bliptrace\Core\Trackers\TrackerException;
use Bliptrace\Core\Trackers\TrackerRegistry;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Open a GitHub/Jira ticket for an issue and link them. The title and summary go
 * through the Scrubber before they leave (PII rule); the stack trace and request
 * context are never sent, only a link back to Bliptrace. Idempotent: an issue that
 * already has a ticket on this connection gets the existing link back.
 */
class CreateTrackerTicket
{
    public function __construct(
        private readonly Scrubber $scrubber,
        private readonly TrackerRegistry $trackers,
    ) {}

    /** @throws TrackerException */
    public function __invoke(Issue $issue, TrackerConnection $connection, ?string $issueUrl = null): TrackerLink
    {
        if ($connection->project_id !== $issue->project_id) {
            throw new InvalidArgumentException('The tracker connection belongs to another project.');
        }

        if (! $connection->enabled) {
            throw new TrackerException('This tracker connection is turned off.');
        }

        $existing = TrackerLink::query()
            ->where('tracker_connection_id', $connection->id)
            ->where('issue_id', $issue->id)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        [$title, $body] = $this->content($issue, $issueUrl);

        try {
            $ticket = $this->trackers->for($connection->provider)->createTicket($connection, $title, $body);
        } catch (TrackerException $e) {
            $connection->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 500), 'last_error_at' => now()])->save();

            throw $e;
        }

        return TrackerLink::create([
            'project_id' => $issue->project_id,
            'issue_id' => $issue->id,
            'tracker_connection_id' => $connection->id,
            'external_id' => $ticket->externalId,
            'external_url' => $ticket->url,
            'external_state' => TrackerLink::OPEN,
            'synced_at' => now(),
        ]);
    }

    /** @return array{0:string,1:string} */
    private function content(Issue $issue, ?string $issueUrl): array
    {
        $safe = $this->scrubber->scrub([
            'type' => $issue->type,
            'message' => (string) $issue->message,
            'culprit' => (string) $issue->culprit,
            'environment' => (string) $issue->environment,
            'release' => (string) $issue->release,
        ]);

        $type = (string) ($safe['type'] ?? 'Error');
        $message = Str::limit(trim((string) ($safe['message'] ?? '')), 500);

        $title = Str::limit($type.($message !== '' ? ': '.Str::squish($message) : ''), 200);

        $lines = array_filter([
            $type.($message !== '' ? ': '.$message : ''),
            '',
            ($safe['culprit'] ?? '') !== '' ? 'Where: '.$safe['culprit'] : null,
            'Level: '.($issue->level->value ?? 'error'),
            ($safe['environment'] ?? '') !== '' ? 'Environment: '.$safe['environment'] : null,
            ($safe['release'] ?? '') !== '' ? 'Release: '.$safe['release'] : null,
            'Occurrences: '.$issue->occurrences_count,
            $issue->first_seen_at !== null ? 'First seen: '.$issue->first_seen_at->toIso8601String() : null,
            '',
            $issueUrl !== null ? 'Open in Bliptrace: '.$issueUrl : 'Bliptrace issue '.$issue->uuid,
            '',
            'Closing this ticket resolves the Bliptrace issue; resolving it in Bliptrace closes this ticket.',
        ], fn ($line) => $line !== null);

        return [$title, implode("\n", $lines)];
    }
}
