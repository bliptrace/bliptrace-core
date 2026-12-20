<?php

declare(strict_types=1);

use Bliptrace\Core\Actions\AddStatusPageComponent;
use Bliptrace\Core\Actions\CheckMissedHeartbeats;
use Bliptrace\Core\Actions\DeleteStatusPage;
use Bliptrace\Core\Actions\MoveStatusPageComponent;
use Bliptrace\Core\Actions\OpenStatusIncident;
use Bliptrace\Core\Actions\PostStatusIncidentUpdate;
use Bliptrace\Core\Actions\RecordHeartbeat;
use Bliptrace\Core\Actions\RemoveStatusPageComponent;
use Bliptrace\Core\Actions\RunUptimeChecks;
use Bliptrace\Core\Actions\SaveStatusPage;
use Bliptrace\Core\Enums\HeartbeatStatus;
use Bliptrace\Core\Enums\StatusIncidentStatus;
use Bliptrace\Core\Enums\StatusLevel;
use Bliptrace\Core\Enums\UptimeStatus;
use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\HeartbeatMonitor;
use Bliptrace\Core\Models\MonitorDailyStat;
use Bliptrace\Core\Models\Project;
use Bliptrace\Core\Models\StatusIncident;
use Bliptrace\Core\Models\StatusPage;
use Bliptrace\Core\Models\StatusPageComponent;
use Bliptrace\Core\Models\UptimeMonitor;
use Bliptrace\Core\StatusPages\MonitorHistory;
use Bliptrace\Core\StatusPages\StatusPageSnapshot;
use Bliptrace\Core\Uptime\HostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->project = Account::create(['name' => 'DevHub'])->projects()->create(['name' => 'Shop']);
    $this->page = app(SaveStatusPage::class)($this->project, ['name' => 'Shop status', 'slug' => 'shop', 'is_public' => true]);
});

function statusUptime(Project $project, array $overrides = []): UptimeMonitor
{
    return UptimeMonitor::create($overrides + [
        'project_id' => $project->id,
        'name' => 'API',
        'url' => 'https://api.example.com/health',
        'interval_minutes' => 5,
    ]);
}

function statusHeartbeat(Project $project, array $overrides = []): HeartbeatMonitor
{
    return HeartbeatMonitor::create($overrides + [
        'project_id' => $project->id,
        'name' => 'Nightly backup',
        'interval_minutes' => 1440,
        'grace_minutes' => 30,
    ]);
}

it('creates a page and validates its address', function (): void {
    $save = app(SaveStatusPage::class);

    expect($this->page->slug)->toBe('shop')->and($this->page->is_public)->toBeTrue()
        ->and($this->project->statusPages()->count())->toBe(1);

    expect(fn () => $save($this->project, ['name' => 'X', 'slug' => 'Shop']))->toThrow(InvalidArgumentException::class, 'already in use')
        ->and(fn () => $save($this->project, ['name' => 'X', 'slug' => 'ab']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $save($this->project, ['name' => 'X', 'slug' => '-shop2']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $save($this->project, ['name' => 'X', 'slug' => 'a--b']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $save($this->project, ['name' => 'X', 'slug' => 'admin']))->toThrow(InvalidArgumentException::class, 'reserved')
        ->and(fn () => $save($this->project, ['name' => '  ', 'slug' => 'other']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $save($this->project, ['name' => 'X', 'slug' => 'other', 'intro' => str_repeat('a', 2001)]))->toThrow(InvalidArgumentException::class);

    $updated = $save($this->project, ['name' => 'Shop', 'slug' => 'shop', 'is_public' => false, 'intro' => ' Hi '], $this->page);
    expect($updated->is_public)->toBeFalse()->and($updated->intro)->toBe('Hi');
});

it('refuses to update a page through another project', function (): void {
    $other = Account::create(['name' => 'Other'])->projects()->create(['name' => 'O']);

    expect(fn () => app(SaveStatusPage::class)($other, ['name' => 'Hijack', 'slug' => 'hijack'], $this->page))
        ->toThrow(InvalidArgumentException::class, 'another project');
});

it('adds monitors of its own project only, once each', function (): void {
    $add = app(AddStatusPageComponent::class);
    $api = statusUptime($this->project);
    $cron = statusHeartbeat($this->project);

    $a = $add($this->page, $api);
    $b = $add($this->page, $cron, 'Backups');

    expect($a->name)->toBe('API')->and($a->kind())->toBe('uptime')
        ->and($b->name)->toBe('Backups')->and($b->kind())->toBe('heartbeat')
        ->and($b->sort_order)->toBeGreaterThan($a->sort_order);

    expect(fn () => $add($this->page, $api))->toThrow(InvalidArgumentException::class, 'already');

    $foreign = statusUptime(Account::create(['name' => 'Other'])->projects()->create(['name' => 'O']));
    expect(fn () => $add($this->page, $foreign))->toThrow(InvalidArgumentException::class, 'another project');
});

it('reorders and removes components', function (): void {
    $add = app(AddStatusPageComponent::class);
    $a = $add($this->page, statusUptime($this->project, ['name' => 'A']));
    $b = $add($this->page, statusUptime($this->project, ['name' => 'B']));

    app(MoveStatusPageComponent::class)($b, 'up');
    expect($this->page->components()->pluck('name')->all())->toBe(['B', 'A']);

    app(MoveStatusPageComponent::class)($b, 'up'); // already first: no-op
    expect($this->page->components()->pluck('name')->all())->toBe(['B', 'A']);

    app(RemoveStatusPageComponent::class)($a);
    expect($this->page->components()->pluck('name')->all())->toBe(['B'])
        ->and(UptimeMonitor::query()->where('name', 'A')->exists())->toBeTrue();
});

it('drops a component when its monitor is deleted', function (): void {
    $api = statusUptime($this->project);
    app(AddStatusPageComponent::class)($this->page, $api);

    $api->delete();

    expect(StatusPageComponent::count())->toBe(0);
});

it('runs an incident through its stages', function (): void {
    $incident = app(OpenStatusIncident::class)($this->page, 'Checkout errors', StatusLevel::Outage, 'Looking into it.');

    expect($incident->status)->toBe(StatusIncidentStatus::Investigating)
        ->and($incident->isResolved())->toBeFalse()
        ->and($incident->updates)->toHaveCount(1);

    $post = app(PostStatusIncidentUpdate::class);
    $post($incident, StatusIncidentStatus::Identified, 'Bad deploy.');
    $post($incident, StatusIncidentStatus::Resolved, 'Rolled back.');

    $incident->refresh();
    expect($incident->status)->toBe(StatusIncidentStatus::Resolved)
        ->and($incident->resolved_at)->not->toBeNull()
        ->and($incident->updates->first()->message)->toBe('Rolled back.');

    $post($incident, StatusIncidentStatus::Monitoring, 'Seeing errors again.');
    expect($incident->refresh()->isResolved())->toBeFalse();

    expect(fn () => app(OpenStatusIncident::class)($this->page, 'X', StatusLevel::Operational, 'm'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $post($incident, StatusIncidentStatus::Monitoring, '  '))->toThrow(InvalidArgumentException::class);
});

it('counts uptime checks per day', function (): void {
    app()->instance(HostResolver::class, new class implements HostResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34'];
        }
    });
    Http::fake(['*' => Http::sequence()->push('ok', 200)->push('no', 500)]);

    $api = statusUptime($this->project);
    $check = app(RunUptimeChecks::class);
    $check->check($api);
    $check->check($api->refresh());

    $stat = MonitorDailyStat::query()->where('uptime_monitor_id', $api->id)->sole();
    expect($stat->checks)->toBe(2)->and($stat->failures)->toBe(1)
        ->and($stat->day->toDateString())->toBe(now('UTC')->toDateString());
});

it('counts heartbeat pings and misses per day', function (): void {
    $cron = statusHeartbeat($this->project);

    app(RecordHeartbeat::class)($cron->token);
    app(RecordHeartbeat::class)($cron->token, failed: true);

    $up = statusHeartbeat($this->project, ['name' => 'Late', 'status' => HeartbeatStatus::Up, 'next_due_at' => now()->subHours(2), 'grace_minutes' => 1]);
    app(CheckMissedHeartbeats::class)();

    expect(MonitorDailyStat::query()->where('heartbeat_monitor_id', $cron->id)->sole()->only(['checks', 'failures']))->toBe(['checks' => 2, 'failures' => 1])
        ->and(MonitorDailyStat::query()->where('heartbeat_monitor_id', $up->id)->sole()->failures)->toBe(1);
});

it('grades a day from its checks', function (int $checks, int $failures, StatusLevel $level): void {
    expect(StatusPageSnapshot::dayLevel($checks, $failures))->toBe($level);
})->with([
    [0, 0, StatusLevel::Unknown],
    [288, 0, StatusLevel::Operational],
    [288, 5, StatusLevel::Degraded],
    [288, 100, StatusLevel::Outage],
]);

it('builds a snapshot with 90 daily bars and the worst level', function (): void {
    $add = app(AddStatusPageComponent::class);
    $api = statusUptime($this->project, ['status' => UptimeStatus::Up]);
    $cron = statusHeartbeat($this->project, ['status' => HeartbeatStatus::Down]);
    $add($this->page, $api);
    $add($this->page, $cron);

    MonitorDailyStat::create(['uptime_monitor_id' => $api->id, 'day' => now('UTC')->subDays(3)->toDateString(), 'checks' => 100, 'failures' => 0]);
    MonitorDailyStat::create(['uptime_monitor_id' => $api->id, 'day' => now('UTC')->toDateString(), 'checks' => 100, 'failures' => 2]);
    MonitorDailyStat::create(['uptime_monitor_id' => $api->id, 'day' => now('UTC')->subDays(200)->toDateString(), 'checks' => 100, 'failures' => 100]);

    $snap = app(StatusPageSnapshot::class)->build($this->page->refresh());

    expect($snap['level'])->toBe(StatusLevel::Outage)
        ->and($snap['components'])->toHaveCount(2)
        ->and($snap['components'][0]['name'])->toBe('API')
        ->and($snap['components'][0]['level'])->toBe(StatusLevel::Operational)
        ->and($snap['components'][0]['uptime'])->toBe(99.0)
        ->and($snap['components'][0]['days'])->toHaveCount(90)
        ->and(end($snap['components'][0]['days'])['level'])->toBe(StatusLevel::Degraded)
        ->and($snap['components'][0]['days'][0]['level'])->toBe(StatusLevel::Unknown)
        ->and($snap['components'][1]['level'])->toBe(StatusLevel::Outage)
        ->and($snap['components'][1]['uptime'])->toBeNull();
});

it('lets an active incident set the page level and lists recent ones', function (): void {
    app(AddStatusPageComponent::class)($this->page, statusUptime($this->project, ['status' => UptimeStatus::Up]));
    app(OpenStatusIncident::class)($this->page, 'Slow search', StatusLevel::Degraded, 'Looking.');
    $old = app(OpenStatusIncident::class)($this->page, 'Old outage', StatusLevel::Outage, 'Down.');
    app(PostStatusIncidentUpdate::class)($old, StatusIncidentStatus::Resolved, 'Fixed.');
    $ancient = app(OpenStatusIncident::class)($this->page, 'Ancient', StatusLevel::Outage, 'Down.');
    app(PostStatusIncidentUpdate::class)($ancient, StatusIncidentStatus::Resolved, 'Fixed.');
    $ancient->forceFill(['resolved_at' => now()->subDays(30)])->save();

    $snap = app(StatusPageSnapshot::class)->build($this->page);

    expect($snap['level'])->toBe(StatusLevel::Degraded)
        ->and(array_column($snap['active_incidents'], 'title'))->toBe(['Slow search'])
        ->and(array_column($snap['recent_incidents'], 'title'))->toBe(['Old outage'])
        ->and($snap['recent_incidents'][0]['updates'])->toHaveCount(2);
});

it('reports an empty page as operational and leaks nothing private', function (): void {
    expect(app(StatusPageSnapshot::class)->build($this->page)['level'])->toBe(StatusLevel::Operational);

    $cron = statusHeartbeat($this->project);
    app(AddStatusPageComponent::class)($this->page, statusUptime($this->project));
    app(AddStatusPageComponent::class)($this->page, $cron);
    app(OpenStatusIncident::class)($this->page, 'Hiccup', StatusLevel::Degraded, 'Short blip.');

    $json = json_encode(app(StatusPageSnapshot::class)->build($this->page->refresh()));

    expect($json)->not->toContain('api.example.com')
        ->not->toContain($cron->token)
        ->not->toContain($this->page->uuid)
        ->not->toContain('"id"')
        ->not->toContain('project');
});

it('deletes a page with its components and incidents', function (): void {
    app(AddStatusPageComponent::class)($this->page, statusUptime($this->project));
    app(OpenStatusIncident::class)($this->page, 'X', StatusLevel::Outage, 'Y');

    app(DeleteStatusPage::class)($this->page);

    expect(StatusPage::count())->toBe(0)->and(StatusPageComponent::count())->toBe(0)
        ->and(StatusIncident::count())->toBe(0)->and(UptimeMonitor::count())->toBe(1);
});

it('keeps history internal to MonitorHistory callers', function (): void {
    $api = statusUptime($this->project);
    $history = new MonitorHistory;
    $history->record($api, false);
    $history->record($api, false);

    expect(MonitorDailyStat::query()->where('uptime_monitor_id', $api->id)->sole()->checks)->toBe(2);
});
