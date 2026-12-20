<?php

declare(strict_types=1);

namespace Bliptrace\Core\Enums;

use CleaniqueCoders\Traitify\Concerns\InteractsWithEnum;
use CleaniqueCoders\Traitify\Contracts\Enum;

/** Health of an HTTP uptime monitor. */
enum UptimeStatus: string implements Enum
{
    use InteractsWithEnum;

    case New = 'new';
    case Up = 'up';
    case Down = 'down';
    case Paused = 'paused';

    public function label(): string
    {
        return match ($this) {
            self::New => 'Waiting for first check',
            self::Up => 'Up',
            self::Down => 'Down',
            self::Paused => 'Paused',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::New => 'Created; the first check runs within a minute.',
            self::Up => 'The last check got the expected response.',
            self::Down => 'Failed as many checks in a row as its threshold allows.',
            self::Paused => 'Not checked and not alerting until resumed.',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::New => 'zinc',
            self::Up => 'green',
            self::Down => 'red',
            self::Paused => 'amber',
        };
    }
}
