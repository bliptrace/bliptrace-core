<?php

declare(strict_types=1);

use Bliptrace\Core\Actions\CheckQuotaThresholds;
use Bliptrace\Core\Actions\SyncAccountQuota;
use Bliptrace\Core\Events\QuotaThresholdReached;
use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\AccountQuota;
use Bliptrace\Core\Models\ProjectUsage;
use Bliptrace\Core\Quota\QuotaPlan;
use Bliptrace\Core\Quota\QuotaUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('bliptrace.quotas.enabled', true);
    config()->set('bliptrace.quotas.monthly_events', ['free' => 1000, 'team' => 10000]);
    config()->set('bliptrace.quotas.spike_per_minute', 600);
    config()->set('bliptrace.default_free_seats', 3);

    $this->account = Account::create(['name' => 'DevHub']);
    $this->project = $this->account->projects()->create(['name' => 'P']);
});

function seedUsage(int $projectId, int $accepted, array $extra = []): void
{
    ProjectUsage::query()->updateOrCreate(
        ['project_id' => $projectId, 'period' => QuotaUsage::period()->toDateString()],
        array_merge(['accepted' => $accepted], $extra),
    );
}

it('syncs the free limit and spike cap when an account is created', function (): void {
    $quota = AccountQuota::query()->where('account_id', $this->account->id)->sole();

    expect($quota->enforced)->toBeTrue()
        ->and($quota->monthly_event_limit)->toBe(1000)
        ->and($quota->spike_per_minute)->toBe(600);
});

it('gives Team accounts the team limit and honours an entitlement override', function (): void {
    $entitlement = $this->account->entitlement()->create(['seats' => 5]);
    expect($this->account->quota()->first()->monthly_event_limit)->toBe(10000);

    $entitlement->update(['monthly_event_limit' => 25000]);
    expect($this->account->quota()->first()->monthly_event_limit)->toBe(25000);
});

it('carries no limits while quotas are switched off', function (): void {
    config()->set('bliptrace.quotas.enabled', false);

    $quota = app(SyncAccountQuota::class)($this->account);

    expect($quota->enforced)->toBeFalse()
        ->and($quota->monthly_event_limit)->toBeNull()
        ->and($quota->spike_per_minute)->toBeNull();
});

it('treats a zero plan default as unlimited', function (): void {
    config()->set('bliptrace.quotas.monthly_events.free', 0);

    expect(app(QuotaPlan::class)->monthlyLimit($this->account))->toBeNull();
});

it('sums usage across the account\'s projects for the current month only', function (): void {
    $other = $this->account->projects()->create(['name' => 'Q']);
    seedUsage($this->project->id, 300, ['dropped_quota' => 5, 'dropped_spike' => 7, 'ignored' => 2]);
    seedUsage($other->id, 200);
    ProjectUsage::query()->create(['project_id' => $other->id, 'period' => QuotaUsage::period()->subMonth()->toDateString(), 'accepted' => 9999]);

    $usage = app(QuotaUsage::class)->forAccount($this->account);

    expect($usage->accepted)->toBe(500)
        ->and($usage->dropped())->toBe(12)
        ->and($usage->ignored)->toBe(2)
        ->and($usage->percent())->toBe(50.0)
        ->and($usage->reached(80))->toBeFalse();
});

it('lists a project\'s last months newest first, zero-filled', function (): void {
    seedUsage($this->project->id, 42);

    $history = app(QuotaUsage::class)->history($this->project, 3);

    expect($history)->toHaveCount(3)
        ->and($history->first()['accepted'])->toBe(42)
        ->and($history->last()['accepted'])->toBe(0)
        ->and($history->first()['period']->isSameMonth(now()))->toBeTrue();
});

it('warns once at 80 %, again at 100 %, and starts over next month', function (): void {
    Event::fake([QuotaThresholdReached::class]);
    $check = app(CheckQuotaThresholds::class);

    seedUsage($this->project->id, 700);
    expect($check())->toBe(0);

    seedUsage($this->project->id, 850);
    expect($check())->toBe(1)
        ->and($check())->toBe(0);
    Event::assertDispatched(QuotaThresholdReached::class, fn ($e) => $e->percent === 80 && $e->usage->accepted === 850);

    seedUsage($this->project->id, 1200);
    expect($check())->toBe(1);
    Event::assertDispatched(QuotaThresholdReached::class, fn ($e) => $e->percent === 100);

    $this->travel(1)->months();
    ProjectUsage::query()->create(['project_id' => $this->project->id, 'period' => QuotaUsage::period()->toDateString(), 'accepted' => 900]);
    expect($check())->toBe(1);
    Event::assertDispatchedTimes(QuotaThresholdReached::class, 3);
});

it('never warns unlimited or unenforced accounts', function (): void {
    Event::fake([QuotaThresholdReached::class]);
    config()->set('bliptrace.quotas.enabled', false);
    seedUsage($this->project->id, 5000);

    expect(app(CheckQuotaThresholds::class)())->toBe(0);
    Event::assertNotDispatched(QuotaThresholdReached::class);
});

it('runs from the scheduled command', function (): void {
    $this->artisan('bliptrace:quotas:check')->assertSuccessful();
});
