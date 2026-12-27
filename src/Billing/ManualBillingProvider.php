<?php

declare(strict_types=1);

namespace Bliptrace\Core\Billing;

use Bliptrace\Core\Contracts\BillingProvider;
use Bliptrace\Core\Models\IngestKey;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Default billing driver: no automated checkout. Capabilities are unlocked
 * manually by an administrator (Admin > Settings > Entitlements). A real
 * provider (Stripe / Billplz / Chip / …) plugs in via config('bliptrace.drivers.billing_provider').
 */
class ManualBillingProvider implements BillingProvider
{
    public function checkoutUrl(int $accountId, string $capability, int $quantity = 1): ?string
    {
        return null;
    }

    public function trafficCheckoutUrl(IngestKey $key, string $interval): ?string
    {
        return null;
    }

    public function cancelSubscription(string $subscriptionId): CarbonImmutable
    {
        // Never pretend: the customer would keep paying.
        throw new LogicException("Subscription {$subscriptionId} must be cancelled in the billing provider that sold it.");
    }
}
