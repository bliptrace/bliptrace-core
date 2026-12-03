<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Contracts\IssueStore;
use Bliptrace\Core\Enums\IssueStatus;
use Bliptrace\Core\Models\Issue;

/**
 * Change an issue's lifecycle state (resolve, reopen, acknowledge, mute).
 * The one path for the dashboard, the internal MCP write API and any other
 * caller; audit comes from the Auditable Issue model. A manual reopen does
 * not set regressed_at: only ingest marks a regression.
 */
class SetIssueStatus
{
    public function __construct(private readonly IssueStore $issues) {}

    public function __invoke(Issue $issue, IssueStatus $status): Issue
    {
        $this->issues->setStatus($issue->uuid, $status);

        return $issue->refresh();
    }
}
