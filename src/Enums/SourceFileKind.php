<?php

declare(strict_types=1);

namespace Bliptrace\Core\Enums;

use CleaniqueCoders\Traitify\Concerns\InteractsWithEnum;
use CleaniqueCoders\Traitify\Contracts\Enum;

/** What an uploaded release artifact is. */
enum SourceFileKind: string implements Enum
{
    use InteractsWithEnum;

    case SourceMap = 'source_map';
    case Minified = 'minified';

    public function label(): string
    {
        return match ($this) {
            self::SourceMap => 'Source map',
            self::Minified => 'Minified file',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::SourceMap => 'A version 3 source map that maps minified positions back to the original source.',
            self::Minified => 'The deployed minified file. Its sourceMappingURL comment says which source map belongs to it.',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::SourceMap => 'indigo',
            self::Minified => 'zinc',
        };
    }
}
