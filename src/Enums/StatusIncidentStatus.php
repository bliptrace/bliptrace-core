<?php

declare(strict_types=1);

namespace Bliptrace\Core\Enums;

use CleaniqueCoders\Traitify\Concerns\InteractsWithEnum;
use CleaniqueCoders\Traitify\Contracts\Enum;

/** Stage of an incident posted on a status page. */
enum StatusIncidentStatus: string implements Enum
{
    use InteractsWithEnum;

    case Investigating = 'investigating';
    case Identified = 'identified';
    case Monitoring = 'monitoring';
    case Resolved = 'resolved';

    public function label(): string
    {
        return match ($this) {
            self::Investigating => 'Investigating',
            self::Identified => 'Identified',
            self::Monitoring => 'Monitoring',
            self::Resolved => 'Resolved',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Investigating => 'We are looking into the problem.',
            self::Identified => 'The cause is known and a fix is in progress.',
            self::Monitoring => 'A fix is in place and we are watching it.',
            self::Resolved => 'The incident is over.',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Investigating => 'red',
            self::Identified => 'orange',
            self::Monitoring => 'blue',
            self::Resolved => 'green',
        };
    }
}
