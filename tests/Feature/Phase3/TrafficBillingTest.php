<?php

declare(strict_types=1);

use Bliptrace\Core\Actions\GrantCapability;
use Bliptrace\Core\Billing\StripeBillingProvider;
use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\BillingEvent;
use Bliptrace\Core\Models\IngestKey;
use Bliptrace\Core\Models\TrafficSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Stripe\StripeClient;

uses(RefreshDatabase::class);

function trafficProvider(array $prices = []): StripeBillingProvider
{
    return new StripeBillingProvider(new StripeClient('sk_test_dummy'), $prices, 'whsec_test_secret', null, null, app(GrantCapability::class));
}

function trafficKey(string $account = 'DevHub'): IngestKey
{
    $project = Account::create(['name' => $account])->projects()->create(['name' => 'Gateway']);

    return IngestKey::create(['project_id' => $project->id, 'name' => 'api', 'prefix' => 'pfx', 'key_hash' => hash('sha256', $account)]);
}

/** @return array{string, string} payload and signature header */
function trafficEvent(string $type, IngestKey $key, string $eventId, string $subscription = 'sub_1', ?int $accountId = null): array
{
    $metadata = ['account_id' => (string) ($accountId ?? $key->project->account_id), 'capability' => 'traffic', 'ingest_key' => $key->uuid, 'interval' => 'year'];
    $object = $type === 'checkout.session.completed'
        ? ['object' => 'checkout.session', 'payment_status' => 'paid', 'amount_total' => 5000, 'currency' => 'usd', 'subscription' => $subscription, 'metadata' => $metadata]
        : ['object' => 'subscription', 'id' => $subscription, 'metadata' => $metadata];
    $payload = json_encode(['id' => $eventId, 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]], JSON_THROW_ON_ERROR);
    $time = time();

    return [$payload, "t={$time},v1=".hash_hmac('sha256', "{$time}.{$payload}", 'whsec_test_secret')];
}

it('starts monitoring one application once, and leaves the others alone', function (): void {
    $key = trafficKey();
    $other = IngestKey::create(['project_id' => $key->project_id, 'name' => 'web', 'prefix' => 'pfy', 'key_hash' => 'other']);
    $event = trafficEvent('checkout.session.completed', $key, 'evt_t1');

    expect(trafficProvider()->handleWebhook(...$event))->toBeTrue()
        ->and(trafficProvider()->handleWebhook(...$event))->toBeFalse()
        ->and($key->monitorsTraffic())->toBeTrue()
        ->and($other->monitorsTraffic())->toBeFalse()
        ->and(TrafficSubscription::sole()->interval)->toBe('year')
        ->and(BillingEvent::sole()->amount)->toBe(5000);
});

it('ends only the subscription that Stripe ended', function (): void {
    $key = trafficKey();
    trafficProvider()->handleWebhook(...trafficEvent('checkout.session.completed', $key, 'evt_a', 'sub_a'));
    trafficProvider()->handleWebhook(...trafficEvent('checkout.session.completed', $key, 'evt_b', 'sub_b'));

    $end = trafficEvent('customer.subscription.deleted', $key, 'evt_c', 'sub_a');
    expect(trafficProvider()->handleWebhook(...$end))->toBeTrue()
        ->and(trafficProvider()->handleWebhook(...$end))->toBeFalse()
        ->and($key->monitorsTraffic())->toBeTrue();

    trafficProvider()->handleWebhook(...trafficEvent('customer.subscription.deleted', $key, 'evt_d', 'sub_b'));
    expect($key->monitorsTraffic())->toBeFalse();
});

it('never turns on another account\'s key', function (): void {
    $key = trafficKey();
    $stranger = Account::create(['name' => 'Other']);

    trafficProvider()->handleWebhook(...trafficEvent('checkout.session.completed', $key, 'evt_x', 'sub_x', $stranger->id));

    expect($key->monitorsTraffic())->toBeFalse()
        ->and(TrafficSubscription::sole()->ingest_key_id)->toBeNull();
});

it('sells a recurring subscription for one key', function (): void {
    $key = trafficKey();
    $params = trafficProvider()->trafficSessionParams($key, 'month', 'price_m');

    expect($params['mode'])->toBe('subscription')
        ->and($params['line_items'])->toBe([['price' => 'price_m', 'quantity' => 1]])
        ->and($params['subscription_data']['metadata'])->toBe($params['metadata'])
        ->and($params['metadata']['ingest_key'])->toBe($key->uuid);
});

it('offers no checkout without a price, for a revoked key, or when already monitored', function (): void {
    $key = trafficKey();
    $provider = trafficProvider(['traffic_month' => 'price_m']);

    expect($provider->trafficCheckoutUrl($key, 'year'))->toBeNull();

    $key->update(['revoked_at' => now()]);
    expect($provider->trafficCheckoutUrl($key, 'month'))->toBeNull();

    $key->update(['revoked_at' => null]);
    TrafficSubscription::create(['account_id' => $key->project->account_id, 'ingest_key_id' => $key->id]);
    expect($provider->trafficCheckoutUrl($key, 'month'))->toBeNull();
});
