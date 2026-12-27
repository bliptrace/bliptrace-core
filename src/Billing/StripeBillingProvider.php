<?php

declare(strict_types=1);

namespace Bliptrace\Core\Billing;

use Bliptrace\Core\Actions\GrantCapability;
use Bliptrace\Core\Actions\RevokeSeats;
use Bliptrace\Core\Contracts\BillingProvider;
use Bliptrace\Core\Models\BillingEvent;
use Bliptrace\Core\Models\IngestKey;
use Bliptrace\Core\Models\TrafficSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Stripe\Checkout\Session;
use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\StripeClient;
use Stripe\Subscription;
use Stripe\Webhook;

/**
 * Stripe billing driver (spec §12–13, #82, ADR-002). Stripe is the only gateway and
 * prices are in USD. Endpoint unlocks are one-time, permanent Checkout purchases
 * (`mode=payment`); seats are a recurring Stripe subscription (`mode=subscription`,
 * no Cashier). Currency and tax follow the Stripe Price + Checkout session. A paid,
 * verified checkout grants the capability; a deleted seat subscription revokes it.
 * Traffic monitoring (ADR-003) is one monthly or yearly subscription per ingest key.
 */
class StripeBillingProvider implements BillingProvider
{
    /**
     * @param  array<string, string|null>  $prices  capability => Stripe one-time Price ID
     */
    public function __construct(
        private readonly StripeClient $stripe,
        private readonly array $prices,
        private readonly ?string $webhookSecret,
        private readonly ?string $successUrl,
        private readonly ?string $cancelUrl,
        private readonly GrantCapability $grant,
        private readonly bool $taxEnabled = false,
        private readonly RevokeSeats $revokeSeats = new RevokeSeats,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config, GrantCapability $grant): self
    {
        /** @var array<string, mixed> $stripe */
        $stripe = (array) ($config['stripe'] ?? []);

        return new self(
            new StripeClient((string) ($stripe['secret'] ?? '')),
            (array) ($stripe['prices'] ?? []),
            isset($stripe['webhook_secret']) ? (string) $stripe['webhook_secret'] : null,
            isset($config['success_url']) ? (string) $config['success_url'] : null,
            isset($config['cancel_url']) ? (string) $config['cancel_url'] : null,
            $grant,
            (bool) ($config['tax_enabled'] ?? false),
        );
    }

    public function checkoutUrl(int $accountId, string $capability, int $quantity = 1): ?string
    {
        $price = $this->prices[$capability] ?? null;

        // No price configured for this capability → manual unlock (no online checkout).
        if (! is_string($price) || $price === '') {
            return null;
        }

        // Quantity only applies to quantifiable capabilities (seats); endpoint
        // unlocks are always a single purchase.
        $quantity = $capability === 'seats' ? max(1, $quantity) : 1;

        return $this->stripe->checkout->sessions->create($this->sessionParams($accountId, $capability, $quantity, $price))->url;
    }

    /**
     * Checkout session parameters. Seats need a recurring Stripe Price and run as a
     * subscription; endpoint unlocks need a one-time Price and run as a payment.
     *
     * @return array<string, mixed>
     */
    public function sessionParams(int $accountId, string $capability, int $quantity, string $price): array
    {
        $metadata = [
            'account_id' => (string) $accountId,
            'capability' => $capability,
            'quantity' => (string) $quantity,
        ];
        $subscription = $capability === 'seats';

        $params = [
            'mode' => $subscription ? 'subscription' : 'payment',
            'line_items' => [['price' => $price, 'quantity' => $quantity]],
            'success_url' => (string) ($this->successUrl ?: ''),
            'cancel_url' => (string) ($this->cancelUrl ?: ''),
            'client_reference_id' => (string) $accountId,
            'metadata' => $metadata,
        ];

        // Mirror the metadata onto the object Stripe keeps, so later events carry it:
        // the Subscription (needed to revoke seats on cancel) or the PaymentIntent.
        $params[$subscription ? 'subscription_data' : 'payment_intent_data'] = ['metadata' => $metadata];

        if ($this->taxEnabled) {
            $params['automatic_tax'] = ['enabled' => true];
        }

        return $params;
    }

    public function trafficCheckoutUrl(IngestKey $key, string $interval): ?string
    {
        $price = $this->prices["traffic_{$interval}"] ?? null;

        if (! is_string($price) || $price === '' || ! $key->isActive() || $key->monitorsTraffic()) {
            return null;
        }

        return $this->stripe->checkout->sessions->create($this->trafficSessionParams($key, $interval, $price))->url;
    }

    /**
     * @return array<string, mixed>
     */
    public function trafficSessionParams(IngestKey $key, string $interval, string $price): array
    {
        $accountId = (string) $key->project->account_id;
        $metadata = [
            'account_id' => $accountId,
            'capability' => 'traffic',
            'ingest_key' => $key->uuid,
            'interval' => $interval,
        ];

        $params = [
            'mode' => 'subscription',
            'line_items' => [['price' => $price, 'quantity' => 1]],
            'success_url' => (string) ($this->successUrl ?: ''),
            'cancel_url' => (string) ($this->cancelUrl ?: ''),
            'client_reference_id' => $accountId,
            'metadata' => $metadata,
            'subscription_data' => ['metadata' => $metadata],
        ];

        if ($this->taxEnabled) {
            $params['automatic_tax'] = ['enabled' => true];
        }

        return $params;
    }

    public function cancelSubscription(string $subscriptionId): CarbonImmutable
    {
        $subscription = $this->stripe->subscriptions->update($subscriptionId, ['cancel_at_period_end' => true]);

        return CarbonImmutable::createFromTimestampUTC((int) $subscription->cancel_at);
    }

    /**
     * Verify a Stripe webhook signature and, for a paid checkout, grant the
     * capability exactly once. Returns true when a grant was applied.
     *
     * @throws SignatureVerificationException on a bad signature
     * @throws \UnexpectedValueException on a malformed payload
     */
    public function handleWebhook(string $payload, string $signature): bool
    {
        $event = Webhook::constructEvent($payload, $signature, (string) $this->webhookSecret);

        if ($event->type === 'customer.subscription.deleted') {
            return ($event->data->object->metadata->capability ?? null) === 'traffic'
                ? $this->endTraffic($event)
                : $this->revokeSeatsFor($event);
        }

        if ($event->type !== 'checkout.session.completed') {
            return false;
        }

        /** @var Session $session */
        $session = $event->data->object;

        if (($session->payment_status ?? null) !== 'paid') {
            return false;
        }

        if (($session->metadata->capability ?? null) === 'traffic') {
            return $this->startTraffic($event, $session);
        }

        $accountId = (int) ($session->metadata->account_id ?? 0);
        $capability = (string) ($session->metadata->capability ?? '');
        $quantity = max(1, (int) ($session->metadata->quantity ?? 1));

        if ($accountId <= 0 || ! in_array($capability, ['custom_api', 'custom_mcp', 'seats'], true)) {
            return false;
        }

        // Idempotency: the (provider, event_id) pair is unique. If this event was
        // already recorded (Stripe redelivery), skip the grant.
        $ledger = BillingEvent::firstOrCreate(
            ['provider' => 'stripe', 'event_id' => $event->id],
            [
                'account_id' => $accountId,
                'capability' => $capability,
                'quantity' => $quantity,
                'amount' => $session->amount_total,
                'currency' => $session->currency ? strtoupper((string) $session->currency) : null,
            ],
        );

        if (! $ledger->wasRecentlyCreated) {
            return false;
        }

        ($this->grant)($accountId, $capability, $quantity);

        $ledger->forceFill(['processed_at' => now()])->save();

        return true;
    }

    /**
     * A paid traffic checkout: start monitoring that application exactly once. The key
     * may have been deleted since; the row is still kept, so the payment is traceable.
     */
    private function startTraffic(Event $event, Session $session): bool
    {
        $accountId = (int) ($session->metadata->account_id ?? 0);
        $subscriptionId = $session->subscription;

        if ($accountId <= 0 || ! is_string($subscriptionId)) {
            return false;
        }

        // One transaction: if saving fails, Stripe's retry must find nothing recorded.
        return DB::transaction(function () use ($event, $session, $accountId, $subscriptionId): bool {
            $ledger = BillingEvent::firstOrCreate(
                ['provider' => 'stripe', 'event_id' => $event->id],
                [
                    'account_id' => $accountId,
                    'capability' => 'traffic',
                    'quantity' => 1,
                    'amount' => $session->amount_total,
                    'currency' => $session->currency ? strtoupper((string) $session->currency) : null,
                    'processed_at' => now(),
                ],
            );

            if (! $ledger->wasRecentlyCreated) {
                return false;
            }

            TrafficSubscription::create([
                'account_id' => $accountId,
                'ingest_key_id' => IngestKey::where('uuid', (string) ($session->metadata->ingest_key ?? ''))
                    ->whereRelation('project', 'account_id', $accountId)
                    ->value('id'),
                'interval' => $session->metadata->interval ?? null,
                'stripe_subscription_id' => $subscriptionId,
            ]);

            return true;
        });
    }

    /** The subscription ended (cancelled, or unpaid after Stripe's retries). Safe to replay. */
    private function endTraffic(Event $event): bool
    {
        return TrafficSubscription::active()
            ->where('stripe_subscription_id', $event->data->object->id)
            ->get()
            ->each(fn (TrafficSubscription $subscription) => $subscription->update(['ended_at' => now()]))
            ->isNotEmpty();
    }

    /**
     * A seat subscription ended (cancelled, or unpaid after Stripe's retries):
     * take its seats back exactly once. Returns true when seats were revoked.
     */
    private function revokeSeatsFor(Event $event): bool
    {
        /** @var Subscription $subscription */
        $subscription = $event->data->object;

        $accountId = (int) ($subscription->metadata->account_id ?? 0);
        $quantity = max(1, (int) ($subscription->metadata->quantity ?? 1));

        if ($accountId <= 0 || ($subscription->metadata->capability ?? null) !== 'seats') {
            return false;
        }

        $ledger = BillingEvent::firstOrCreate(
            ['provider' => 'stripe', 'event_id' => $event->id],
            ['account_id' => $accountId, 'capability' => 'seats', 'quantity' => $quantity],
        );

        if (! $ledger->wasRecentlyCreated) {
            return false;
        }

        ($this->revokeSeats)($accountId, $quantity);

        $ledger->forceFill(['processed_at' => now()])->save();

        return true;
    }
}
