<?php

declare(strict_types=1);

namespace Bliptrace\Core\Quota;

use Carbon\CarbonImmutable;

/** One account's event usage for one month, against its effective limit. */
final readonly class AccountUsage
{
    public function __construct(
        public CarbonImmutable $period,
        public bool $enforced,
        public ?int $limit,
        public int $accepted,
        public int $droppedQuota,
        public int $droppedSpike,
        public int $ignored,
    ) {}

    /** Percent of the limit used, or null when nothing is limited. */
    public function percent(): ?float
    {
        if (! $this->enforced || $this->limit === null) {
            return null;
        }

        if ($this->limit === 0) {
            return 100.0;
        }

        return round($this->accepted / $this->limit * 100, 1);
    }

    public function reached(int $percent): bool
    {
        $used = $this->percent();

        return $used !== null && $used >= $percent;
    }

    public function dropped(): int
    {
        return $this->droppedQuota + $this->droppedSpike;
    }
}
