<?php

declare(strict_types=1);

use Bliptrace\Core\Actions\CheckDevices;
use Bliptrace\Core\Enums\DeviceStatus;
use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::fake();
    $this->freezeSecond();
    $this->project = Account::create(['name' => 'DevHub'])->projects()->create(['name' => 'Fleet']);
    $this->project->alertRules()->create(['channel' => 'webhook', 'target' => ['url' => 'https://hooks.test/dev'], 'enabled' => true]);
});

/** Check in as bliptrace-api would: due after two missed 15-minute intervals. */
function checkIn(int $projectId, string $id, string $source = 'app', array $extra = []): Device
{
    $device = Device::query()->firstOrNew(['project_id' => $projectId, 'external_id' => $id]);
    $device->fill(["{$source}_seen_at" => now(), "{$source}_due_at" => now()->addMinutes(30), 'offline_at' => null] + $extra)->save();

    return $device->refresh();
}

function deviceAlerts(): array
{
    return Http::recorded()->map(fn ($pair) => $pair[0]['message'])->values()->all();
}

it('stays online until two check-ins are missed, alerts once, and announces the return', function (): void {
    $device = checkIn($this->project->id, 'pi-1');

    $this->travel(30)->minutes();
    expect(app(CheckDevices::class)())->toBe(0);

    $this->travel(1)->minutes();
    expect(app(CheckDevices::class)())->toBe(1)->and(app(CheckDevices::class)())->toBe(0)
        ->and($device->refresh()->status)->toBe(DeviceStatus::Offline);

    checkIn($this->project->id, 'pi-1');
    app(CheckDevices::class)();
    expect($device->refresh()->status)->toBe(DeviceStatus::Online)->and(deviceAlerts())->toBe([
        '[Devices not reporting] 1 device stopped reporting: pi-1',
        '[Devices back] 1 device reporting again: pi-1',
    ]);
});

it('sends one alert for a group that fails together, per project', function (): void {
    foreach (range(1, 12) as $i) {
        checkIn($this->project->id, "cold-{$i}", extra: ['group' => 'Cold room']);
    }
    $other = Account::create(['name' => 'Other'])->projects()->create(['name' => 'Quiet']);
    checkIn($other->id, 'theirs');

    $this->travel(31)->minutes();
    expect(app(CheckDevices::class)())->toBe(13)->and(deviceAlerts())->toHaveCount(1)
        ->and(deviceAlerts()[0])->toStartWith('[Devices not reporting] Cold room: 12 devices stopped reporting: ')
        ->toEndWith('and 2 more')->not->toContain('theirs');
});

it('tells a stopped app from a silent device', function (): void {
    $device = checkIn($this->project->id, 'pi-1');
    $this->travel(31)->minutes();
    checkIn($this->project->id, 'pi-1', 'device');

    app(CheckDevices::class)();
    expect($device->refresh()->status)->toBe(DeviceStatus::AppStopped)
        ->and(deviceAlerts()[0])->toContain('pi-1 (app stopped, device on)');

    // Then the whole device goes: the outage is already announced.
    $this->travel(31)->minutes();
    app(CheckDevices::class)();
    expect($device->refresh()->status)->toBe(DeviceStatus::Offline)->and(deviceAlerts())->toHaveCount(1);
});

it('is online when only the independent signal was ever used, or only that one is silent', function (): void {
    $binary = checkIn($this->project->id, 'binary-only', 'device');
    $both = checkIn($this->project->id, 'both', 'device');
    $this->travel(20)->minutes();
    checkIn($this->project->id, 'binary-only', 'device');
    checkIn($this->project->id, 'both');
    $this->travel(20)->minutes();

    app(CheckDevices::class)();
    expect($binary->refresh()->status)->toBe(DeviceStatus::Online)->and($both->refresh()->status)->toBe(DeviceStatus::Online);
});

it('goes offline at once when a gateway reports a disconnect', function (): void {
    checkIn($this->project->id, 'gw');
    $device = checkIn($this->project->id, 'bike-1', extra: ['via' => 'gw']);
    $device->update(['offline_at' => now()]);

    app(CheckDevices::class)();
    expect($device->refresh()->status)->toBe(DeviceStatus::Offline)->and(deviceAlerts())->toHaveCount(1);
});

it('blames the gateway, not the devices behind it, and lets them settle when it returns', function (): void {
    $gateway = checkIn($this->project->id, 'gw');
    $bikes = [checkIn($this->project->id, 'bike-1', extra: ['via' => 'gw']), checkIn($this->project->id, 'bike-2', extra: ['via' => 'gw'])];

    $this->travel(31)->minutes();
    app(CheckDevices::class)();
    expect($gateway->refresh()->status)->toBe(DeviceStatus::Offline)
        ->and($bikes[0]->refresh()->status)->toBe(DeviceStatus::Unknown)
        ->and(deviceAlerts())->toBe(['[Devices not reporting] 1 device stopped reporting: gw']);

    checkIn($this->project->id, 'gw');
    app(CheckDevices::class)();
    checkIn($this->project->id, 'bike-1', extra: ['via' => 'gw']);
    app(CheckDevices::class)();
    expect($bikes[0]->refresh()->status)->toBe(DeviceStatus::Online)
        ->and($bikes[1]->refresh()->status)->toBe(DeviceStatus::Unknown);

    // bike-2 never returned: after a normal silence it is a fault of its own.
    $this->travel(20)->minutes();
    checkIn($this->project->id, 'gw');
    checkIn($this->project->id, 'bike-1', extra: ['via' => 'gw']);
    $this->travel(11)->minutes();
    app(CheckDevices::class)();
    expect($bikes[1]->refresh()->status)->toBe(DeviceStatus::Offline)
        ->and(deviceAlerts()[2])->toBe('[Devices not reporting] 1 device stopped reporting: bike-2');
});

it('removes devices with their project', function (): void {
    checkIn($this->project->id, 'pi-1');
    $this->project->forceDelete();
    expect(Device::query()->count())->toBe(0);
});

it('gives PagerDuty one incident per outage, and webhooks the device list', function (): void {
    $this->project->alertRules()->create(['channel' => 'pagerduty', 'target' => ['routing_key' => 'rk'], 'enabled' => true]);
    checkIn($this->project->id, 'pi-1');
    $this->travel(31)->minutes();
    app(CheckDevices::class)();
    checkIn($this->project->id, 'pi-1');
    app(CheckDevices::class)();

    $sent = Http::recorded()->map(fn ($pair) => $pair[0]);
    $pages = $sent->filter(fn ($r) => str_contains($r->url(), 'pagerduty'))->values();
    expect($pages)->toHaveCount(1)
        ->and($pages[0]['payload']['severity'])->toBe('error')
        ->and($pages[0]['payload']['custom_details']['devices'][0]['id'])->toBe('pi-1');

    $hook = $sent->first(fn ($r) => str_contains($r->url(), 'hooks.test'));
    expect($hook['count'])->toBe(1)->and($hook['devices'][0]['status'])->toBe('offline');
});
