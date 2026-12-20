<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Grouping\GroupingRuleAttributes;
use Bliptrace\Core\Models\GroupingRule;
use Bliptrace\Core\Models\Project;
use InvalidArgumentException;

/**
 * Create or update a project's grouping rule. A new rule goes last. The ingest API picks
 * the change up with the project's ingest key, within its 30 s key cache.
 */
class SaveGroupingRule
{
    public function __construct(private readonly GroupingRuleAttributes $attributes) {}

    /**
     * @param  array{name: string, match_field: string, match_tag?: string|null, pattern: string, action: string, group_as?: string|null, split_by?: string|null, enabled?: bool}  $attributes
     *
     * @throws InvalidArgumentException
     */
    public function __invoke(Project $project, array $attributes, ?GroupingRule $rule = null): GroupingRule
    {
        if ($rule !== null && $rule->project_id !== $project->id) {
            throw new InvalidArgumentException('That rule belongs to another project.');
        }

        $values = $this->attributes->validate($attributes);

        if ($rule === null) {
            $max = (int) config('bliptrace.grouping.max_rules', 50);
            $count = GroupingRule::query()->where('project_id', $project->id)->count();
            if ($count >= $max) {
                throw new InvalidArgumentException("A project can have at most {$max} grouping rules.");
            }

            $rule = new GroupingRule([
                'project_id' => $project->id,
                'position' => (int) GroupingRule::query()->where('project_id', $project->id)->max('position') + 1,
            ]);
        }

        $rule->fill($values)->save();

        return $rule;
    }
}
