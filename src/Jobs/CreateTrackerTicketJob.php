<?php

declare(strict_types=1);

namespace Bliptrace\Core\Jobs;

use Bliptrace\Core\Actions\CreateTrackerTicket;
use Bliptrace\Core\Models\Issue;
use Bliptrace\Core\Models\TrackerConnection;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Auto-create: open a ticket for a new issue in the background, with retries. */
class CreateTrackerTicketJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    public function __construct(
        public readonly int $issueId,
        public readonly int $connectionId,
        public readonly ?string $issueUrl = null,
    ) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function handle(CreateTrackerTicket $create): void
    {
        $issue = Issue::find($this->issueId);
        $connection = TrackerConnection::find($this->connectionId);

        if ($issue === null || $connection === null || ! $connection->enabled || $connection->project_id !== $issue->project_id) {
            return;
        }

        $create($issue, $connection, $this->issueUrl);
    }
}
