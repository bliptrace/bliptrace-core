<?php

declare(strict_types=1);

use Bliptrace\Core\Actions\ArchiveProject;
use Bliptrace\Core\Actions\CancelTraffic;
use Bliptrace\Core\Actions\MoveTraffic;
use Bliptrace\Core\Contracts\BillingProvider;
use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\IngestKey;
use Bliptrace\Core\Models\Project;
use Bliptrace\Core\Models\TrafficSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function lifecycleKey(?Project $project = null): IngestKey
{
    $project ??= Account::create(['name' => 'Lifecycle'])->projects()->create(['name' => 'Gateway']);

    return IngestKey::create(['project_id' => $project->id, 'name' => 'k'.uniqid(), 'prefix' => 'pfx', 'key_hash' => hash('sha256', uniqid('', true))]);
}

function lifecycleSubscription(IngestKey $key, ?string $stripe): TrafficSubscription
{
    return TrafficSubscription::create(['account_id' => $key->project->account_id, 'ingest_key_id' => $key->id, 'stripe_subscription_id' => $stripe]);
}

it('stops a paid add-on renewing once, and ends a grant at once', function (): void {
    $key = lifecycleKey();
    $paid = lifecycleSubscription($key, 'sub_1');
    $grant = lifecycleSubscription(lifecycleKey($key->project), null);
    $until = CarbonImmutable::parse('2027-01-20 00:00:00', 'UTC');
    $this->mock(BillingProvider::class)->shouldReceive('cancelSubscription')->once()->with('sub_1')->andReturn($until);

    app(CancelTraffic::class)($key->id, (int) $grant->ingest_key_id);
    app(CancelTraffic::class)($key->id);

    expect($paid->refresh()->cancels_at?->equalTo($until))->toBeTrue()->and($paid->ended_at)->toBeNull()
        ->and($grant->refresh()->ended_at)->not->toBeNull();
});

it('does not archive a project whose add-on could not be cancelled', function (): void {
    $key = lifecycleKey();
    lifecycleSubscription($key, 'sub_2');
    $this->mock(BillingProvider::class)->shouldReceive('cancelSubscription')->andThrow(new RuntimeException('Stripe is down'));

    expect(fn () => app(ArchiveProject::class)($key->project))->toThrow(RuntimeException::class)
        ->and($key->project->fresh()->trashed())->toBeFalse()->and($key->fresh()->isActive())->toBeTrue();
});

it('moves the add-on and its history to a replacement key of the same project only', function (): void {
    $old = lifecycleKey();
    $new = lifecycleKey($old->project);
    lifecycleSubscription($old, 'sub_3');
    DB::table('traffic_series')->insert(['project_id' => $old->project_id, 'ingest_key_id' => $old->id, 'kind' => 'http', 'route' => '/', 'status' => '2xx']);

    expect(fn () => app(MoveTraffic::class)($old, lifecycleKey()))->toThrow(InvalidArgumentException::class);
    app(MoveTraffic::class)($old, $new);

    expect($new->monitorsTraffic())->toBeTrue()->and($old->monitorsTraffic())->toBeFalse()
        ->and(DB::table('traffic_series')->where('ingest_key_id', $new->id)->count())->toBe(1);
});
