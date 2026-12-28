<?php

declare(strict_types=1);

namespace Bliptrace\Core\Enums;

use CleaniqueCoders\Traitify\Concerns\InteractsWithEnum;
use CleaniqueCoders\Traitify\Contracts\Enum;

/** What a device's signals say about it (ADR-004). */
enum DeviceStatus: string implements Enum
{
    use InteractsWithEnum;

    case Online = 'online';
    case AppStopped = 'app_stopped';
    case Offline = 'offline';
    case Unknown = 'unknown';

    public function label(): string
    {
        return match ($this) {
            self::Online => 'Online',
            self::AppStopped => 'App stopped',
            self::Offline => 'Not reporting',
            self::Unknown => 'Unknown',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Online => 'Checked in on time.',
            self::AppStopped => 'The device is on, but its app has stopped checking in.',
            self::Offline => 'Missed two check-ins, or its gateway reported it disconnected.',
            self::Unknown => 'Its gateway is not reporting, so we cannot tell.',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Online => 'green',
            self::AppStopped => 'amber',
            self::Offline => 'red',
            self::Unknown => 'zinc',
        };
    }

    public function isFault(): bool
    {
        return $this === self::AppStopped || $this === self::Offline;
    }
}
