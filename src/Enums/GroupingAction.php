<?php

declare(strict_types=1);

namespace Bliptrace\Core\Enums;

use CleaniqueCoders\Traitify\Concerns\InteractsWithEnum;
use CleaniqueCoders\Traitify\Contracts\Enum;

/** What a matching grouping rule does to an occurrence's fingerprint. */
enum GroupingAction: string implements Enum
{
    use InteractsWithEnum;

    case Group = 'group';
    case Split = 'split';
    case Ignore = 'ignore';

    public function label(): string
    {
        return match ($this) {
            self::Group => 'Group together',
            self::Split => 'Split by field',
            self::Ignore => 'Ignore',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Group => 'Every match lands in one issue with the name you give.',
            self::Split => 'The default grouping, further split by a field such as environment or a tag.',
            self::Ignore => 'Matches are dropped at ingest: not stored, not counted towards the quota.',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Group => 'blue',
            self::Split => 'violet',
            self::Ignore => 'zinc',
        };
    }
}
