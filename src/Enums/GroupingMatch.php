<?php

declare(strict_types=1);

namespace Bliptrace\Core\Enums;

use CleaniqueCoders\Traitify\Concerns\InteractsWithEnum;
use CleaniqueCoders\Traitify\Contracts\Enum;

/** What part of an occurrence a grouping rule's pattern is matched against. */
enum GroupingMatch: string implements Enum
{
    use InteractsWithEnum;

    case ExceptionType = 'exception_type';
    case Message = 'message';
    case Path = 'path';
    case Tag = 'tag';

    public function label(): string
    {
        return match ($this) {
            self::ExceptionType => 'Exception type',
            self::Message => 'Message',
            self::Path => 'File path',
            self::Tag => 'Tag',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::ExceptionType => 'The exception class or error type, e.g. QueryException.',
            self::Message => 'The exception message (after PII scrubbing).',
            self::Path => 'Any stack frame\'s file path, e.g. app/Jobs/.',
            self::Tag => 'The value of one tag sent by the SDK.',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::ExceptionType => 'red',
            self::Message => 'blue',
            self::Path => 'violet',
            self::Tag => 'amber',
        };
    }
}
