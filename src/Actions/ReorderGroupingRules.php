<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Models\GroupingRule;
use Bliptrace\Core\Models\Project;
use Illuminate\Support\Facades\DB;

/**
 * Put a project's grouping rules in the given order (first match wins). Uuids of other
 * projects are ignored; rules left out keep their relative order after the listed ones.
 */
class ReorderGroupingRules
{
    /** @param list<string> $uuids */
    public function __invoke(Project $project, array $uuids): void
    {
        DB::transaction(function () use ($project, $uuids): void {
            $rules = GroupingRule::query()
                ->where('project_id', $project->id)
                ->orderBy('position')->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('uuid');

            $ordered = collect($uuids)
                ->filter(fn (string $uuid): bool => $rules->has($uuid))
                ->unique()
                ->map(fn (string $uuid): GroupingRule => $rules->get($uuid))
                ->merge($rules->reject(fn (GroupingRule $rule): bool => in_array($rule->uuid, $uuids, true))->values())
                ->values();

            foreach ($ordered as $position => $rule) {
                if ($rule->position !== $position + 1) {
                    $rule->position = $position + 1;
                    $rule->save();
                }
            }
        });
    }

    /** Move one rule up or down by one place. */
    public function move(GroupingRule $rule, int $by): void
    {
        $project = Project::query()->findOrFail($rule->project_id);
        $uuids = GroupingRule::query()
            ->where('project_id', $rule->project_id)
            ->orderBy('position')->orderBy('id')
            ->pluck('uuid')
            ->map(fn (mixed $uuid): string => (string) $uuid)
            ->values()
            ->all();

        $from = array_search($rule->uuid, $uuids, true);
        if ($from === false) {
            return;
        }

        $to = max(0, min(count($uuids) - 1, $from + $by));
        array_splice($uuids, $from, 1);
        array_splice($uuids, $to, 0, [$rule->uuid]);

        ($this)($project, $uuids);
    }
}
