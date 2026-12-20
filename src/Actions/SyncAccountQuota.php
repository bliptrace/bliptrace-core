<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\AccountQuota;
use Bliptrace\Core\Quota\QuotaPlan;

/**
 * Writes an account's effective quota to account_quotas, where the Go ingest API reads
 * it with the ingest key (within its 30 s key cache). Runs when the account or its
 * entitlement changes, and hourly from bliptrace:quotas:check so a config change lands.
 * While quotas are switched off the row says so and carries no limits.
 */
class SyncAccountQuota
{
    public function __construct(private readonly QuotaPlan $plan) {}

    public function __invoke(Account $account): AccountQuota
    {
        $enforced = $this->plan->enabled();

        /** @var AccountQuota $quota */
        $quota = AccountQuota::query()->firstOrNew(['account_id' => $account->id]);
        $quota->fill([
            'enforced' => $enforced,
            'monthly_event_limit' => $enforced ? $this->plan->monthlyLimit($account) : null,
            'spike_per_minute' => $enforced ? $this->plan->spikePerMinute() : null,
        ]);

        if ($quota->isDirty() || ! $quota->exists) {
            $quota->save();
        }

        return $quota;
    }
}
