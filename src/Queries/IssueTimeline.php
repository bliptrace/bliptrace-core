<?php

declare(strict_types=1);

namespace Bliptrace\Core\Queries;

use Bliptrace\Core\Models\Issue;
use Bliptrace\Core\Models\IssueComment;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Models\Audit;

/**
 * One issue's activity, newest first: first seen, regressions, status and
 * assignee changes (from the audit trail) and comments. Actors are host-app
 * user ids; the caller resolves names.
 *
 * @phpstan-type Entry array{at: Carbon, kind: string, user_id: int|null, from: string|null, to: string|null, body: string|null, comment_uuid: string|null}
 */
class IssueTimeline
{
    /** @return list<Entry> */
    public function __invoke(Issue $issue, int $limit = 100): array
    {
        $entries = [];

        if ($issue->first_seen_at !== null) {
            $entries[] = $this->entry($issue->first_seen_at, 'first_seen');
        }

        if ($issue->regressed_at !== null) {
            $entries[] = $this->entry($issue->regressed_at, 'regressed');
        }

        $audits = Audit::query()
            ->where('auditable_type', $issue->getMorphClass())
            ->where('auditable_id', $issue->id)
            ->where('event', 'updated')
            ->latest('id')
            ->limit($limit)
            ->get();

        foreach ($audits as $audit) {
            $old = (array) $audit->old_values;
            $new = (array) $audit->new_values;

            foreach (['status' => 'status', 'assignee_user_id' => 'assigned'] as $field => $kind) {
                if (array_key_exists($field, $new)) {
                    $entries[] = $this->entry(
                        Carbon::parse($audit->created_at),
                        $kind,
                        $this->actor($audit->getAttribute('user_id')),
                        $this->scalar($old[$field] ?? null),
                        $this->scalar($new[$field]),
                    );
                }
            }
        }

        $comments = IssueComment::query()
            ->where('issue_id', $issue->id)
            ->latest('id')
            ->limit($limit)
            ->get();

        foreach ($comments as $comment) {
            $entries[] = $this->entry(
                $comment->created_at ?? now(),
                'comment',
                $comment->user_id,
                body: $comment->body,
                commentUuid: $comment->uuid,
            );
        }

        usort($entries, fn (array $a, array $b): int => $b['at'] <=> $a['at']);

        return array_slice($entries, 0, $limit);
    }

    /** @return Entry */
    private function entry(
        Carbon $at,
        string $kind,
        ?int $userId = null,
        ?string $from = null,
        ?string $to = null,
        ?string $body = null,
        ?string $commentUuid = null,
    ): array {
        return ['at' => $at, 'kind' => $kind, 'user_id' => $userId, 'from' => $from, 'to' => $to, 'body' => $body, 'comment_uuid' => $commentUuid];
    }

    private function actor(mixed $userId): ?int
    {
        return is_numeric($userId) ? (int) $userId : null;
    }

    private function scalar(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }
}
