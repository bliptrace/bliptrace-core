<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Grouping\GroupingRuleAttributes;
use Bliptrace\Core\Grouping\GroupingRuleMatcher;
use Bliptrace\Core\Models\GroupingRule;
use Bliptrace\Core\Models\Issue;
use Bliptrace\Core\Models\Project;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * "Which recent occurrences would this rule match": runs an (unsaved) rule over the
 * project's latest occurrences of the last 7 days (bounded by
 * bliptrace.grouping.preview_limit) and reports the matches by current issue.
 */
class PreviewGroupingRule
{
    public function __construct(
        private readonly GroupingRuleAttributes $attributes,
        private readonly GroupingRuleMatcher $matcher,
    ) {}

    /**
     * @param  array{match_field: string, match_tag?: string|null, pattern: string, action: string, group_as?: string|null, split_by?: string|null}  $attributes
     * @return array{scanned: int, matched: int, issues: list<array{uuid: string, type: string|null, message: string|null, matched: int}>}
     *
     * @throws InvalidArgumentException
     */
    public function __invoke(Project $project, array $attributes, int $top = 10): array
    {
        $rule = new GroupingRule($this->attributes->validate($attributes, requireName: false));

        $rows = DB::table('occurrences')
            ->where('project_id', $project->id)
            ->where('occurred_at', '>=', now()->subDays(7))
            ->orderByDesc('occurred_at')
            ->limit(max(1, (int) config('bliptrace.grouping.preview_limit', 500)))
            ->get(['issue_uuid', 'payload']);

        $byIssue = [];
        foreach ($rows as $row) {
            $payload = is_string($row->payload) ? json_decode($row->payload, true) : (array) $row->payload;
            if (is_array($payload) && $this->matcher->matches($rule, $payload)) {
                $uuid = (string) $row->issue_uuid;
                $byIssue[$uuid] = ($byIssue[$uuid] ?? 0) + 1;
            }
        }

        arsort($byIssue);
        $topIssues = array_slice($byIssue, 0, $top, true);
        $issues = Issue::query()
            ->where('project_id', $project->id)
            ->whereIn('uuid', array_keys($topIssues))
            ->get(['uuid', 'type', 'message'])
            ->keyBy('uuid');

        $list = [];
        foreach ($topIssues as $uuid => $count) {
            $issue = $issues->get($uuid);
            $list[] = [
                'uuid' => (string) $uuid,
                'type' => $issue?->type,
                'message' => $issue?->message,
                'matched' => $count,
            ];
        }

        return ['scanned' => $rows->count(), 'matched' => array_sum($byIssue), 'issues' => $list];
    }
}
