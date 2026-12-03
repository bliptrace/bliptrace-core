<?php

declare(strict_types=1);

namespace G8Scope\Core\Actions;

use G8Scope\Core\Contracts\IssueStore;
use G8Scope\Core\Models\Issue;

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
