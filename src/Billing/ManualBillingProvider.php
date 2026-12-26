<?php

declare(strict_types=1);

namespace Bliptrace\Core\Billing;

use Bliptrace\Core\Contracts\BillingProvider;
use Bliptrace\Core\Models\IngestKey;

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
}
