<?php

declare(strict_types=1);

use Bliptrace\Core\Actions\CreateUptimeMonitor;
use Bliptrace\Core\Actions\DeleteUptimeMonitor;
use Bliptrace\Core\Actions\RunUptimeChecks;
use Bliptrace\Core\Actions\SetUptimePaused;
use Bliptrace\Core\Actions\UpdateUptimeMonitor;
use Bliptrace\Core\Enums\UptimeStatus;
use Bliptrace\Core\Exceptions\UnsafeUrlException;
use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\UptimeMonitor;
use Bliptrace\Core\Uptime\HostResolver;
use Bliptrace\Core\Uptime\UrlGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

final class FakeHostResolver implements HostResolver
{
    /** @var array<string, list<string>> */
    public array $records = ['status.example.com' => ['93.184.216.34']];

    public function resolve(string $host): array
    {
        return $this->records[$host] ?? [];
    }
}

const UPTIME_HOOK = 'https://hooks.test/uptime';

beforeEach(function (): void {
    $this->resolver = new FakeHostResolver;
    $this->resolver->records['hooks.test'] = ['93.184.216.35'];
    app()->instance(HostResolver::class, $this->resolver);

    $this->project = Account::create(['name' => 'DevHub'])->projects()->create(['name' => 'P']);
    $this->project->alertRules()->create(['channel' => 'webhook', 'target' => ['url' => UPTIME_HOOK], 'enabled' => true]);
});

/** @param  array<string, mixed>  $overrides */
function uptimeMonitor(object $test, array $overrides = []): UptimeMonitor
{
    return app(CreateUptimeMonitor::class)($test->project, $overrides + [
        'name' => 'Homepage',
        'url' => 'https://status.example.com/health',
        'interval_minutes' => 5,
        'failure_threshold' => 2,
    ]);
}

/** Fake the monitored site with a status (or a thrown exception) and the alert hook with 200. */
function fakeSite(int|Throwable $result): void
{
    // Http::fake stacks stubs and the first match wins, so later calls only swap the result.
    static $current = null;
    static $faked = null;
    $current = $result;

    if ($faked === app()) {
        return;
    }
    $faked = app();

    Http::fake(function (Request $request) use (&$current) {
        if ($request->url() === UPTIME_HOOK) {
            return Http::response('ok');
        }

        if ($current instanceof Throwable) {
            throw $current;
        }

        return Http::response('', $current);
    });
}

function uptimeEvents(): array
{
    return Http::recorded()
        ->filter(fn ($pair) => $pair[0]->url() === UPTIME_HOOK)
        ->map(fn ($pair) => $pair[0]['event'])
        ->values()
        ->all();
}

function sweep(): array
{
    return app(RunUptimeChecks::class)();
}

describe('url guard', function () {
    it('refuses unsafe urls', function (string $url, array $records = []): void {
        $this->resolver->records += $records;
        app(UrlGuard::class)->check($url);
    })->with([
        'ftp scheme' => ['ftp://status.example.com/'],
        'file scheme' => ['file:///etc/passwd'],
        'gopher scheme' => ['gopher://status.example.com/'],
        'no scheme' => ['status.example.com/health'],
        'credentials' => ['https://user:pass@status.example.com/'],
        'loopback literal' => ['http://127.0.0.1/'],
        'metadata literal' => ['http://169.254.169.254/latest/meta-data/'],
        'private 10/8' => ['http://10.1.2.3/'],
        'private 172.16/12' => ['http://172.20.0.5/'],
        'private 192.168/16' => ['http://192.168.1.1/'],
        'cgnat' => ['http://100.64.0.1/'],
        'multicast' => ['http://224.0.0.1/'],
        'unspecified' => ['http://0.0.0.0/'],
        'ipv6 loopback' => ['http://[::1]/'],
        'ipv6 unique local' => ['http://[fd00::1]/'],
        'ipv6 link local' => ['http://[fe80::1]/'],
        'ipv4-mapped ipv6' => ['http://[::ffff:127.0.0.1]/'],
        'name resolving to loopback' => ['http://localhost.example/', ['localhost.example' => ['127.0.0.1']]],
        'name with one private record' => ['http://mixed.example/', ['mixed.example' => ['93.184.216.34', '10.0.0.1']]],
        'name resolving to private ipv6' => ['http://v6.example/', ['v6.example' => ['fd12::1']]],
        'unresolvable name' => ['http://nowhere.example/'],
    ])->throws(UnsafeUrlException::class);

    it('accepts a public https url and pins its address', function (): void {
        $target = app(UrlGuard::class)->check('https://status.example.com/health');

        expect($target->ip)->toBe('93.184.216.34')
            ->and($target->port)->toBe(443)
            ->and($target->curlResolve())->toBe('status.example.com:443:93.184.216.34');
    });

    it('accepts public ip literals including ipv6', function (): void {
        expect(app(UrlGuard::class)->check('http://[2606:4700::1111]:8080/')->curlResolve())->toBe('2606:4700::1111:8080:[2606:4700::1111]');
        expect(app(UrlGuard::class)->check('http://1.1.1.1/')->ip)->toBe('1.1.1.1');
    });
});

describe('saving', function () {
    it('creates a new monitor due for its first check now', function (): void {
        $monitor = uptimeMonitor($this);

        expect($monitor->status)->toBe(UptimeStatus::New)
            ->and($monitor->method)->toBe('GET')
            ->and($monitor->timeout_seconds)->toBe(10)
            ->and($monitor->next_check_at->lessThanOrEqualTo(now()))->toBeTrue();
    });

    it('refuses a private url on create and on update', function (): void {
        expect(fn () => uptimeMonitor($this, ['url' => 'http://10.0.0.1/']))->toThrow(UnsafeUrlException::class);

        $monitor = uptimeMonitor($this);
        expect(fn () => app(UpdateUptimeMonitor::class)($monitor, ['name' => 'x', 'url' => 'http://192.168.0.1/', 'interval_minutes' => 5]))
            ->toThrow(UnsafeUrlException::class);
        expect($monitor->fresh()->url)->toBe('https://status.example.com/health');
    });

    it('rejects bad input', function (array $overrides): void {
        uptimeMonitor($this, $overrides);
    })->with([
        'blank name' => [['name' => ' ']],
        'post method' => [['method' => 'POST']],
        'bad expected status' => [['expected_status' => 99]],
        'zero interval' => [['interval_minutes' => 0]],
        'interval over a day' => [['interval_minutes' => 1441]],
        'timeout over 30s' => [['timeout_seconds' => 31]],
        'zero threshold' => [['failure_threshold' => 0]],
    ])->throws(InvalidArgumentException::class);

    it('rechecks soon after the url changes', function (): void {
        $monitor = uptimeMonitor($this);
        $monitor->forceFill(['next_check_at' => now()->addHour()])->save();

        $this->resolver->records['api.example.com'] = ['93.184.216.40'];
        app(UpdateUptimeMonitor::class)($monitor, ['name' => 'API', 'url' => 'https://api.example.com/', 'interval_minutes' => 5]);

        expect($monitor->fresh()->next_check_at->lessThanOrEqualTo(now()))->toBeTrue();
    });

    it('deletes', function (): void {
        app(DeleteUptimeMonitor::class)(uptimeMonitor($this));

        expect(UptimeMonitor::count())->toBe(0);
    });
});

describe('checks', function () {
    it('marks a monitor up and schedules the next check by its interval', function (): void {
        $this->freezeSecond();
        fakeSite(200);
        $monitor = uptimeMonitor($this);

        expect(sweep())->toBe(['checked' => 1, 'down' => 0, 'recovered' => 0]);

        $monitor->refresh();
        expect($monitor->status)->toBe(UptimeStatus::Up)
            ->and($monitor->last_status_code)->toBe(200)
            ->and($monitor->last_error)->toBeNull()
            ->and($monitor->next_check_at->equalTo(now()->addMinutes(5)))->toBeTrue()
            ->and(uptimeEvents())->toBe([]);

        // Not due again until the interval passes.
        expect(sweep()['checked'])->toBe(0);
    });

    it('goes down only after the failure threshold and alerts once', function (): void {
        fakeSite(503);
        $monitor = uptimeMonitor($this, ['failure_threshold' => 3]);

        foreach ([1, 2] as $failure) {
            sweep();
            $monitor->refresh();
            expect($monitor->consecutive_failures)->toBe($failure)
                ->and($monitor->status)->not->toBe(UptimeStatus::Down);
            $monitor->forceFill(['next_check_at' => now()->subSecond()])->save();
        }

        expect(sweep()['down'])->toBe(1);
        $monitor->refresh();
        expect($monitor->status)->toBe(UptimeStatus::Down)
            ->and($monitor->down_since)->not->toBeNull()
            ->and($monitor->last_error)->toBe('Unexpected HTTP status 503');

        // Still failing: no second down alert.
        $monitor->forceFill(['next_check_at' => now()->subSecond()])->save();
        sweep();
        expect(uptimeEvents())->toBe(['uptime_down']);
    });

    it('alerts recovered once when a down monitor answers again', function (): void {
        fakeSite(500);
        $monitor = uptimeMonitor($this, ['failure_threshold' => 1]);
        sweep();

        fakeSite(204);
        foreach ([1, 2] as $i) {
            $monitor->forceFill(['next_check_at' => now()->subSecond()])->save();
            sweep();
        }

        $monitor->refresh();
        expect($monitor->status)->toBe(UptimeStatus::Up)
            ->and($monitor->down_since)->toBeNull()
            ->and($monitor->consecutive_failures)->toBe(0)
            ->and(uptimeEvents())->toBe(['uptime_down', 'uptime_recovered']);
    });

    it('counts a timeout as a failure', function (): void {
        fakeSite(new ConnectionException('cURL error 28: Operation timed out'));
        $monitor = uptimeMonitor($this, ['failure_threshold' => 1]);

        sweep();

        $monitor->refresh();
        expect($monitor->status)->toBe(UptimeStatus::Down)
            ->and($monitor->last_status_code)->toBeNull()
            ->and($monitor->last_error)->toContain('timed out');
    });

    it('honours an exact expected status', function (): void {
        fakeSite(200);
        $monitor = uptimeMonitor($this, ['expected_status' => 401, 'failure_threshold' => 1]);

        sweep();

        expect($monitor->fresh()->status)->toBe(UptimeStatus::Down);
    });

    it('does not follow redirects and treats a 3xx as up', function (): void {
        Http::fake(fn () => Http::response('', 302, ['Location' => 'http://169.254.169.254/']));
        $monitor = uptimeMonitor($this);

        sweep();

        expect($monitor->fresh()->status)->toBe(UptimeStatus::Up)
            ->and(Http::recorded())->toHaveCount(1);
    });

    it('refuses a host that rebinds to a private address at check time', function (): void {
        fakeSite(200);
        $monitor = uptimeMonitor($this, ['failure_threshold' => 1]);
        $this->resolver->records['status.example.com'] = ['127.0.0.1'];

        sweep();

        $monitor->refresh();
        expect($monitor->status)->toBe(UptimeStatus::Down)
            ->and($monitor->last_error)->toStartWith('Refused:');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'status.example.com'));
    });

    it('skips paused monitors and resumes fresh', function (): void {
        fakeSite(500);
        $monitor = uptimeMonitor($this, ['failure_threshold' => 1]);
        app(SetUptimePaused::class)($monitor, true);

        expect(sweep()['checked'])->toBe(0)
            ->and($monitor->fresh()->status)->toBe(UptimeStatus::Paused);

        app(SetUptimePaused::class)($monitor, false);
        expect($monitor->fresh()->status)->toBe(UptimeStatus::New)
            ->and(sweep()['checked'])->toBe(1);
    });

    it('keeps alerting other rules when one channel fails', function (): void {
        $this->project->alertRules()->create(['channel' => 'webhook', 'target' => ['url' => 'https://broken.test/x'], 'enabled' => true]);
        $this->resolver->records['broken.test'] = ['93.184.216.36'];
        Http::fake(function (Request $request) {
            if ($request->url() === 'https://broken.test/x') {
                throw new ConnectionException('refused');
            }

            return $request->url() === UPTIME_HOOK ? Http::response('ok') : Http::response('', 500);
        });
        uptimeMonitor($this, ['failure_threshold' => 1]);

        expect(sweep()['down'])->toBe(1)
            ->and(uptimeEvents())->toBe(['uptime_down']);
    });

    it('runs from the scheduled command', function (): void {
        fakeSite(200);
        uptimeMonitor($this);

        $this->artisan('bliptrace:uptime:check')->expectsOutputToContain('1 checked')->assertSuccessful();
    });
});
