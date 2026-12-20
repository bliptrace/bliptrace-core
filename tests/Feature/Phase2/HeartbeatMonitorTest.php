<?php

declare(strict_types=1);

use Bliptrace\Core\Actions\CheckMissedHeartbeats;
use Bliptrace\Core\Actions\RecordHeartbeat;
use Bliptrace\Core\Actions\RotateHeartbeatToken;
use Bliptrace\Core\Actions\SaveHeartbeatMonitor;
use Bliptrace\Core\Actions\SetHeartbeatPaused;
use Bliptrace\Core\Enums\HeartbeatStatus;
use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\HeartbeatMonitor;
use Bliptrace\Core\Notifications\Channels\PagerDutyChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::fake();
    $this->project = Account::create(['name' => 'DevHub'])->projects()->create(['name' => 'P']);
    $this->project->alertRules()->create(['channel' => 'webhook', 'target' => ['url' => 'https://hooks.test/hb'], 'enabled' => true]);
    $this->monitor = app(SaveHeartbeatMonitor::class)($this->project, ['name' => 'Nightly backup', 'interval_minutes' => 60, 'grace_minutes' => 5]);
});

function hookEvents(): array
{
    return Http::recorded()
        ->filter(fn ($pair) => $pair[0]->url() === 'https://hooks.test/hb')
        ->map(fn ($pair) => $pair[0]['event'])
        ->values()
        ->all();
}

it('creates a new monitor with a secret token and no schedule yet', function (): void {
    expect($this->monitor->status)->toBe(HeartbeatStatus::New)
        ->and($this->monitor->token)->toStartWith('hb_')
        ->and(strlen($this->monitor->token))->toBe(43)
        ->and($this->monitor->next_due_at)->toBeNull()
        ->and($this->monitor->toArray())->not->toHaveKey('token');
});

it('rejects bad input', function (array $attributes): void {
    app(SaveHeartbeatMonitor::class)($this->project, $attributes);
})->with([
    'blank name' => [['name' => '  ', 'interval_minutes' => 5]],
    'zero interval' => [['name' => 'x', 'interval_minutes' => 0]],
    'negative grace' => [['name' => 'x', 'interval_minutes' => 5, 'grace_minutes' => -1]],
])->throws(InvalidArgumentException::class);

it('refuses to save another project\'s monitor', function (): void {
    $other = Account::create(['name' => 'X'])->projects()->create(['name' => 'Q']);
    app(SaveHeartbeatMonitor::class)($other, ['name' => 'x', 'interval_minutes' => 5], $this->monitor);
})->throws(InvalidArgumentException::class);

it('ignores unknown tokens', function (): void {
    expect(app(RecordHeartbeat::class)('hb_nope'))->toBeNull()
        ->and(app(RecordHeartbeat::class)(''))->toBeNull();
});

it('does not watch a monitor until its first ping', function (): void {
    $this->travel(10)->days();

    expect(app(CheckMissedHeartbeats::class)())->toBe(0)
        ->and($this->monitor->refresh()->status)->toBe(HeartbeatStatus::New);
});

it('goes down once interval plus grace passes, alerting once, and recovers on the next ping', function (): void {
    app(RecordHeartbeat::class)($this->monitor->token);
    expect($this->monitor->refresh()->status)->toBe(HeartbeatStatus::Up);

    $this->travel(64)->minutes();
    expect(app(CheckMissedHeartbeats::class)())->toBe(0); // inside the grace period

    $this->travel(2)->minutes();
    expect(app(CheckMissedHeartbeats::class)())->toBe(1)
        ->and(app(CheckMissedHeartbeats::class)())->toBe(0); // still down: no repeat alert

    $monitor = $this->monitor->refresh();
    expect($monitor->status)->toBe(HeartbeatStatus::Down)
        ->and($monitor->down_since)->not->toBeNull();

    app(RecordHeartbeat::class)($monitor->token);
    expect($monitor->refresh()->status)->toBe(HeartbeatStatus::Up)
        ->and($monitor->down_since)->toBeNull()
        ->and(hookEvents())->toBe(['heartbeat_missed', 'heartbeat_recovered']);
});

it('alerts at once on a failure ping', function (): void {
    app(RecordHeartbeat::class)($this->monitor->token, failed: true);
    app(RecordHeartbeat::class)($this->monitor->token, failed: true);

    expect($this->monitor->refresh()->status)->toBe(HeartbeatStatus::Down)
        ->and(hookEvents())->toBe(['heartbeat_failed']);
});

it('skips spike rules and disabled rules', function (): void {
    $this->project->alertRules()->create(['channel' => 'webhook', 'target' => ['url' => 'https://hooks.test/spike'], 'conditions' => ['threshold' => 10], 'enabled' => true]);
    $this->project->alertRules()->create(['channel' => 'webhook', 'target' => ['url' => 'https://hooks.test/off'], 'enabled' => false]);

    app(RecordHeartbeat::class)($this->monitor->token, failed: true);

    Http::assertSentCount(1);
});

it('keeps sweeping when one channel throws', function (): void {
    $this->project->alertRules()->create(['channel' => 'carrier-pigeon', 'target' => [], 'enabled' => true]);
    app(RecordHeartbeat::class)($this->monitor->token);
    $this->travel(2)->hours();

    expect(app(CheckMissedHeartbeats::class)())->toBe(1)
        ->and(hookEvents())->toBe(['heartbeat_missed']);
});

it('does not alert while paused and starts a fresh interval on resume', function (): void {
    app(RecordHeartbeat::class)($this->monitor->token);
    app(SetHeartbeatPaused::class)($this->monitor->refresh(), true);
    $this->travel(1)->days();

    expect(app(CheckMissedHeartbeats::class)())->toBe(0);

    $monitor = app(SetHeartbeatPaused::class)($this->monitor->refresh(), false);
    expect($monitor->status)->toBe(HeartbeatStatus::Up)
        ->and($monitor->next_due_at->greaterThan(now()))->toBeTrue()
        ->and(app(CheckMissedHeartbeats::class)())->toBe(0);
});

it('moves the due time when the interval changes', function (): void {
    app(RecordHeartbeat::class)($this->monitor->token);
    $monitor = app(SaveHeartbeatMonitor::class)($this->project, ['name' => 'Nightly backup', 'interval_minutes' => 1440], $this->monitor->refresh());

    expect((int) round($monitor->last_ping_at->diffInMinutes($monitor->next_due_at)))->toBe(1440);
});

it('rotates the token so the old URL stops working', function (): void {
    $old = $this->monitor->token;
    app(RotateHeartbeatToken::class)($this->monitor);

    expect(app(RecordHeartbeat::class)($old))->toBeNull()
        ->and(app(RecordHeartbeat::class)($this->monitor->token))->not->toBeNull();
});

it('triggers and resolves one PagerDuty incident per outage', function (): void {
    $this->project->alertRules()->delete();
    $this->project->alertRules()->create(['channel' => 'pagerduty', 'target' => ['routing_key' => 'rk'], 'enabled' => true]);

    app(RecordHeartbeat::class)($this->monitor->token, failed: true);
    app(RecordHeartbeat::class)($this->monitor->token);

    $sent = Http::recorded()->map(fn ($pair) => $pair[0])->filter(fn ($r) => $r->url() === PagerDutyChannel::ENDPOINT)->values();
    expect($sent)->toHaveCount(2)
        ->and($sent[0]['event_action'])->toBe('trigger')
        ->and($sent[0]['dedup_key'])->toBe('bliptrace-heartbeat-'.$this->monitor->uuid)
        ->and($sent[1]['event_action'])->toBe('resolve')
        ->and($sent[1]['dedup_key'])->toBe('bliptrace-heartbeat-'.$this->monitor->uuid);
});

it('registers the check command on the scheduler', function (): void {
    $this->artisan('bliptrace:heartbeats:check')->assertSuccessful();
    expect(HeartbeatMonitor::count())->toBe(1);
});
