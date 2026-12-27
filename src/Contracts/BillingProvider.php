<?php

declare(strict_types=1);

namespace Bliptrace\Core\Contracts;

use Bliptrace\Core\Models\IngestKey;
use Carbon\CarbonImmutable;

/**
 * Pluggable billing backend (spec §12–13). Entitlement is a one-time, permanent
 * unlock — so this returns a checkout URL to purchase a capability, or null when
 * billing is handled manually (the default). On a successful purchase the provider
 * grants the account Entitlement (the same flags the admin grant sets).
 */
interface BillingProvider
{
    /**
     * Checkout URL to purchase a capability for an account, or null when billing
     * is manual / no provider is configured. `$quantity` applies to quantifiable
     * capabilities (seats); it is ignored for the one-off endpoint unlocks.
     *
     * @param  'custom_api'|'custom_mcp'|'seats'  $capability
     */
    public function checkoutUrl(int $accountId, string $capability, int $quantity = 1): ?string;

    /**
     * Checkout URL for the traffic monitoring add-on on one application (ADR-003),
     * or null when it is not for sale online, or the key is revoked or already monitored.
     *
     * @param  'month'|'year'  $interval
     */
    public function trafficCheckoutUrl(IngestKey $key, string $interval): ?string;

    /** Stop a subscription renewing. Returns when the time already paid for ends. */
    public function cancelSubscription(string $subscriptionId): CarbonImmutable;
}
