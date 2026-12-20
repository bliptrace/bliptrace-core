<?php

declare(strict_types=1);

namespace Bliptrace\Core\Quota;

use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\Entitlement;

/**
 * The quota rules: plan defaults from config('bliptrace.quotas'), overridden by the
 * account's entitlement. Team = more seats than the free allowance, as everywhere else.
 */
final class QuotaPlan
{
    public function enabled(): bool
    {
        return (bool) config('bliptrace.quotas.enabled', false);
    }

    public function isTeam(?Entitlement $entitlement): bool
    {
        return $entitlement !== null
            && $entitlement->seats > (int) config('bliptrace.default_free_seats', 3);
    }

    /** Accepted events allowed per month; null means unlimited. */
    public function monthlyLimit(Account $account): ?int
    {
        /** @var Entitlement|null $entitlement */
        $entitlement = $account->entitlement()->first();

        if ($entitlement?->monthly_event_limit !== null) {
            return max(0, $entitlement->monthly_event_limit);
        }

        $plan = $this->isTeam($entitlement) ? 'team' : 'free';
        $limit = config("bliptrace.quotas.monthly_events.{$plan}");

        return is_numeric($limit) && (int) $limit > 0 ? (int) $limit : null;
    }

    /** The default per-project burst cap; null means no cap. */
    public function spikePerMinute(): ?int
    {
        $cap = (int) config('bliptrace.quotas.spike_per_minute', 0);

        return $cap > 0 ? $cap : null;
    }

    /** @return list<int> warning thresholds in percent, ascending */
    public function warnAt(): array
    {
        $thresholds = array_values(array_unique(array_filter(
            array_map('intval', (array) config('bliptrace.quotas.warn_at_percent', [80, 100])),
            static fn (int $p): bool => $p > 0,
        )));
        sort($thresholds);

        return $thresholds;
    }
}
