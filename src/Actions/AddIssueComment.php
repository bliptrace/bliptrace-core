<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Models\Issue;
use Bliptrace\Core\Models\IssueComment;
use InvalidArgumentException;

/** Leave a comment on an issue. Callers authorize; this only validates the body. */
class AddIssueComment
{
    public const MAX_LENGTH = 5000;

    public function __invoke(Issue $issue, ?int $userId, string $body): IssueComment
    {
        $body = trim($body);

        if ($body === '' || mb_strlen($body) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('A comment must be between 1 and '.self::MAX_LENGTH.' characters.');
        }

        return IssueComment::create([
            'issue_id' => $issue->id,
            'user_id' => $userId,
            'body' => $body,
        ]);
    }
}
