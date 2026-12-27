<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Contracts\BillingProvider;
use Bliptrace\Core\Models\TrafficSubscription;

/**
 * Cancels the traffic add-on of applications (ingest keys). A paid one stops renewing
 * and runs to the end of the time paid for; the provider's webhook then ends it. An
 * admin grant ends at once. Safe to repeat.
 */
class CancelTraffic
{
    public function __construct(private readonly BillingProvider $billing) {}

    public function __invoke(int ...$ingestKeyIds): void
    {
        TrafficSubscription::active()
            ->whereIn('ingest_key_id', $ingestKeyIds)
            ->whereNull('cancels_at')
            ->get()
            ->each(fn (TrafficSubscription $subscription) => $subscription->update(
                $subscription->stripe_subscription_id === null
                    ? ['ended_at' => now()]
                    : ['cancels_at' => $this->billing->cancelSubscription($subscription->stripe_subscription_id)],
            ));
    }
}
