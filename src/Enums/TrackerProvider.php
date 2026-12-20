<?php

declare(strict_types=1);

namespace Bliptrace\Core\Enums;

use CleaniqueCoders\Traitify\Concerns\InteractsWithEnum;
use CleaniqueCoders\Traitify\Contracts\Enum;

/** External issue trackers a project can sync with. */
enum TrackerProvider: string implements Enum
{
    use InteractsWithEnum;

    case GitHub = 'github';
    case Jira = 'jira';

    public function label(): string
    {
        return match ($this) {
            self::GitHub => 'GitHub Issues',
            self::Jira => 'Jira Cloud',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::GitHub => 'Open GitHub issues from Bliptrace issues and keep their open/closed state in sync.',
            self::Jira => 'Open Jira Cloud issues from Bliptrace issues and keep their status in sync.',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::GitHub => 'zinc',
            self::Jira => 'blue',
        };
    }
}
