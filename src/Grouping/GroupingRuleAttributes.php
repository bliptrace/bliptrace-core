<?php

declare(strict_types=1);

namespace Bliptrace\Core\Grouping;

use Bliptrace\Core\Enums\GroupingAction;
use Bliptrace\Core\Enums\GroupingMatch;
use InvalidArgumentException;

/**
 * Validates and normalises a grouping rule's editable fields. Shared by
 * SaveGroupingRule and PreviewGroupingRule, so a preview never runs a pattern the
 * ingest API would refuse.
 */
final class GroupingRuleAttributes
{
    public const MAX_NAME = 120;

    public const MAX_GROUP_AS = 120;

    /** split_by: a fixed field, or tag:<name>. */
    public const SPLIT_FIELDS = ['environment', 'release', 'message'];

    private const TAG_NAME = '/^[A-Za-z0-9_.:-]{1,64}$/';

    /**
     * @param  array{name?: string, match_field: string, match_tag?: string|null, pattern: string, action: string, group_as?: string|null, split_by?: string|null, enabled?: bool}  $attributes
     * @return array{name: string, match_field: GroupingMatch, match_tag: string|null, pattern: string, action: GroupingAction, group_as: string|null, split_by: string|null, enabled: bool}
     *
     * @throws InvalidArgumentException
     */
    public function validate(array $attributes, bool $requireName = true): array
    {
        $name = trim((string) ($attributes['name'] ?? ''));
        if ($requireName && ($name === '' || mb_strlen($name) > self::MAX_NAME)) {
            throw new InvalidArgumentException('A rule needs a name of 1 to '.self::MAX_NAME.' characters.');
        }

        $match = GroupingMatch::tryFrom((string) $attributes['match_field'])
            ?? throw new InvalidArgumentException('Choose what the rule matches.');

        $tag = null;
        if ($match === GroupingMatch::Tag) {
            $tag = trim((string) ($attributes['match_tag'] ?? ''));
            if (preg_match(self::TAG_NAME, $tag) !== 1) {
                throw new InvalidArgumentException('Enter the tag name (letters, digits, _ . : -, up to 64).');
            }
        }

        $pattern = (string) $attributes['pattern'];
        $error = SafeRegex::error($pattern, (int) config('bliptrace.grouping.max_pattern_length', 255));
        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        $action = GroupingAction::tryFrom((string) $attributes['action'])
            ?? throw new InvalidArgumentException('Choose what the rule does.');

        $groupAs = null;
        $splitBy = null;
        if ($action === GroupingAction::Group) {
            $groupAs = trim((string) ($attributes['group_as'] ?? ''));
            if ($groupAs === '' || mb_strlen($groupAs) > self::MAX_GROUP_AS) {
                throw new InvalidArgumentException('Name the group (1 to '.self::MAX_GROUP_AS.' characters).');
            }
        } elseif ($action === GroupingAction::Split) {
            $splitBy = trim((string) ($attributes['split_by'] ?? ''));
            if (! self::validSplit($splitBy)) {
                throw new InvalidArgumentException('Split by environment, release, message or tag:<name>.');
            }
        }

        return [
            'name' => $name,
            'match_field' => $match,
            'match_tag' => $tag,
            'pattern' => $pattern,
            'action' => $action,
            'group_as' => $groupAs,
            'split_by' => $splitBy,
            'enabled' => (bool) ($attributes['enabled'] ?? true),
        ];
    }

    public static function validSplit(string $splitBy): bool
    {
        if (in_array($splitBy, self::SPLIT_FIELDS, true)) {
            return true;
        }

        return str_starts_with($splitBy, 'tag:') && preg_match(self::TAG_NAME, substr($splitBy, 4)) === 1;
    }
}
