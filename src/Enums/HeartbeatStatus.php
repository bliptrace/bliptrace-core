<?php

declare(strict_types=1);

namespace Bliptrace\Core\Enums;

use CleaniqueCoders\Traitify\Concerns\InteractsWithEnum;
use CleaniqueCoders\Traitify\Contracts\Enum;

/** Health of a heartbeat (cron) monitor. */
enum HeartbeatStatus: string implements Enum
{
    use InteractsWithEnum;

    case New = 'new';
    case Up = 'up';
    case Down = 'down';
    case Paused = 'paused';

    public function label(): string
    {
        return match ($this) {
            self::New => 'Waiting for first ping',
            self::Up => 'Up',
            self::Down => 'Down',
            self::Paused => 'Paused',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::New => 'Created; it starts watching after the first ping.',
            self::Up => 'Pinged within its interval and grace period.',
            self::Down => 'Missed its interval and grace period, or reported a failure.',
            self::Paused => 'Not watched; the next ping resumes it.',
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
