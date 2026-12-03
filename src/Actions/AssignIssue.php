<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Contracts\IssueStore;
use Bliptrace\Core\Models\Issue;

/** Assign an issue to a user (internal id), or unassign it with null. */
class AssignIssue
{
    public function __construct(private readonly IssueStore $issues) {}

    public function __invoke(Issue $issue, ?int $userId): Issue
    {
        $this->issues->assign($issue->uuid, $userId);

        return $issue->refresh();
    }
}
