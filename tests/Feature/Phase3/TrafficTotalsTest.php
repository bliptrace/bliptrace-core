<?php

declare(strict_types=1);

use Bliptrace\Core\Apm\TrafficTotals;
use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\IngestKey;
use Bliptrace\Core\Models\TrafficSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function totalsKey(): IngestKey
{
    $project = Account::create(['name' => 'Totals'])->projects()->create(['name' => 'Gateway']);

    return IngestKey::create(['project_id' => $project->id, 'name' => 'api', 'prefix' => 'pfx', 'key_hash' => hash('sha256', uniqid('', true))]);
}

/** @param array<string, mixed> $point */
function trafficPoint(IngestKey $key, string $route, string $status, array $point): int
{
    $identity = ['ingest_key_id' => $key->id, 'kind' => 'http', 'route' => $route, 'method' => 'GET', 'status' => $status, 'environment' => ''];
    DB::table('traffic_series')->insertOrIgnore($identity + ['project_id' => $key->project_id]);
    $id = (int) DB::table('traffic_series')->where($identity)->value('id');
    DB::table('traffic_points')->insert($point + ['at' => now('UTC')->subMinutes(10), 'series_id' => $id, 'instance' => 1]);

    return $id;
}

it('adds up requests, failures and times from the totals', function (): void {
    $key = totalsKey();
    trafficPoint($key, '/orders/{id}', '2xx', ['count' => 90, 'sum_ms' => 900, 'b1' => 90]);
    trafficPoint($key, '/orders/{id}', '5xx', ['count' => 10, 'sum_ms' => 3000, 'b7' => 10]);
    trafficPoint(totalsKey(), '/someone-else', '2xx', ['count' => 999, 'sum_ms' => 1, 'b0' => 999]);

    $totals = new TrafficTotals;
    foreach (['1h', '24h', '7d', '30d', '1y'] as $range) {
        $s = $totals->summary([$key->id], $range);
        expect($s['count'])->toBe(100)->and($s['errors'])->toBe(10)->and($s['error_rate'])->toBe(0.1)
            ->and($s['avg'])->toBe(39.0)->and($s['p95'])->toBe(375.0);
        expect(array_sum(array_column($totals->timeline([$key->id], $range), 'count')))->toBe(100);
    }

    $routes = $totals->routes([$key->id], '24h');
    expect($routes)->toHaveCount(1)->and($routes[0]['route'])->toBe('/orders/{id}')->and($routes[0]['errors'])->toBe(10);
    expect($totals->summary([], '24h')['count'])->toBe(0)->and($totals->lastSeen([$key->id]))->not->toBeNull();
});

it('estimates percentiles inside a bucket and stops at the last bound', function (): void {
    $empty = array_fill(0, 15, 0);
    expect(TrafficTotals::percentile($empty, 0.95))->toBe(0.0)
        ->and(TrafficTotals::percentile([0, 0, 0, 100] + $empty, 0.5))->toBe(37.5)
        ->and(TrafficTotals::percentile(array_replace($empty, [14 => 5]), 0.5))->toBe(10000.0);
});

it('deletes the traffic of an ended add-on only after 30 days', function (?int $endedDaysAgo, int $left): void {
    $key = totalsKey();
    trafficPoint($key, '/', '2xx', ['count' => 1, 'sum_ms' => 1]);
    TrafficSubscription::create([
        'account_id' => $key->project->account_id, 'ingest_key_id' => $key->id,
        'ended_at' => $endedDaysAgo === null ? null : now()->subDays($endedDaysAgo),
    ]);

    $this->artisan('bliptrace:traffic:purge')->assertSuccessful();

    expect(DB::table('traffic_series')->where('ingest_key_id', $key->id)->count())->toBe($left);
})->with([[null, 1], [29, 1], [31, 0]]);
