<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Events\QuotaThresholdReached;
use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Quota\QuotaPlan;
use Bliptrace\Core\Quota\QuotaUsage;

/**
 * Re-syncs every account's quota, then fires QuotaThresholdReached for each account that
 * crossed a warning threshold (80 % and 100 % by default) this month and has not yet
 * been warned at that level. A new month starts the warnings again.
 */
class CheckQuotaThresholds
{
    public function __construct(
        private readonly SyncAccountQuota $sync,
        private readonly QuotaUsage $usage,
        private readonly QuotaPlan $plan,
    ) {}

    /** @return int how many warnings were fired */
    public function __invoke(): int
    {
        $thresholds = $this->plan->warnAt();
        $fired = 0;

        foreach (Account::query()->orderBy('id')->cursor() as $account) {
            $quota = ($this->sync)($account);
            if (! $quota->enforced || $quota->monthly_event_limit === null || $thresholds === []) {
                continue;
            }

            $usage = $this->usage->forAccount($account);
            $reached = array_values(array_filter($thresholds, fn (int $p): bool => $usage->reached($p)));
            if ($reached === []) {
                continue;
            }

            $highest = max($reached);
            $samePeriod = $quota->warned_period?->toDateString() === $usage->period->toDateString();
            if ($samePeriod && (int) $quota->warned_percent >= $highest) {
                continue;
            }

            $quota->forceFill(['warned_period' => $usage->period->toDateString(), 'warned_percent' => $highest])->save();
            QuotaThresholdReached::dispatch($account, $highest, $usage);
            $fired++;
        }

        return $fired;
    }
}
