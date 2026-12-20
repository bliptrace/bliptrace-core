<?php

declare(strict_types=1);

namespace Bliptrace\Core\Enums;

use CleaniqueCoders\Traitify\Concerns\InteractsWithEnum;
use CleaniqueCoders\Traitify\Contracts\Enum;

/** How a status page component, day or whole page is doing, worst last. */
enum StatusLevel: string implements Enum
{
    use InteractsWithEnum;

    case Unknown = 'unknown';
    case Operational = 'operational';
    case Degraded = 'degraded';
    case Outage = 'outage';

    public function label(): string
    {
        return match ($this) {
            self::Unknown => 'No data',
            self::Operational => 'Operational',
            self::Degraded => 'Degraded performance',
            self::Outage => 'Outage',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Unknown => 'Not checked yet, or paused.',
            self::Operational => 'Working normally.',
            self::Degraded => 'Working, but with some failures.',
            self::Outage => 'Not working.',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Unknown => 'zinc',
            self::Operational => 'green',
            self::Degraded => 'amber',
            self::Outage => 'red',
        };
    }

    /** Severity rank used to pick the worst level; Unknown never wins. */
    public function rank(): int
    {
        return match ($this) {
            self::Unknown => 0,
            self::Operational => 1,
            self::Degraded => 2,
            self::Outage => 3,
        };
    }

    /** The worse of two levels. */
    public function worst(self $other): self
    {
        return $other->rank() > $this->rank() ? $other : $this;
    }

    /** @return list<self> levels an incident may declare */
    public static function impacts(): array
    {
        return [self::Degraded, self::Outage];
    }
}
