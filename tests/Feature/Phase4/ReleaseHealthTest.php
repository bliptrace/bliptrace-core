<?php

declare(strict_types=1);

use Bliptrace\Core\Analytics\ReleaseHealth;
use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\Deploy;
use Bliptrace\Core\Stores\PostgresOccurrenceStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('compares two releases: new issues + occurrence delta', function (): void {
    $store = app(PostgresOccurrenceStore::class);

    $account = Account::create(['name' => 'DevHub']);
    $project = $account->projects()->create(['name' => 'P']);
    $rel1 = 'app@'.Str::random(6);
    $rel2 = 'app@'.Str::random(6);

    // shared issue in both releases + a new one only in after
    $project->issues()->create(['fingerprint' => 'shared', 'type' => 'E', 'release' => $rel1]);
    $project->issues()->create(['fingerprint' => 'shared', 'type' => 'E', 'release' => $rel2, 'fingerprint' => 'shared2']);
    $project->issues()->create(['fingerprint' => 'newfp', 'type' => 'E', 'release' => $rel2]);

    foreach (['a', 'b'] as $e) {
        $store->record(['project_id' => $project->id, 'issue_uuid' => (string) Str::uuid(), 'fingerprint' => 'fp', 'release' => $rel1, 'event_id' => (string) Str::uuid()]);
    }
    foreach (['c', 'd', 'e'] as $e) {
        $store->record(['project_id' => $project->id, 'issue_uuid' => (string) Str::uuid(), 'fingerprint' => 'fp', 'release' => $rel2, 'event_id' => (string) Str::uuid()]);
    }

    $health = app(ReleaseHealth::class)->compare($project->id, $rel1, $rel2);

    expect($health['before']['occurrences'])->toBe(2)
        ->and($health['after']['occurrences'])->toBe(3)
        ->and($health['occurrence_delta'])->toBe(1)
        ->and($health['new_issues'])->toBeGreaterThanOrEqual(1)
        ->and($health['regressed'])->toBeTrue();
});

it('reports error-based health per release and environment', function (): void {
    $store = app(PostgresOccurrenceStore::class);
    $project = Account::create(['name' => 'H'])->projects()->create(['name' => 'P']);
    $now = now();

    $record = function (string $release, string $env, ?string $user, $at) use ($store, $project): void {
        $store->record([
            'project_id' => $project->id, 'issue_uuid' => (string) Str::uuid(), 'fingerprint' => 'fp',
            'release' => $release, 'environment' => $env, 'event_id' => (string) Str::uuid(),
            'occurred_at' => $at->copy()->utc()->format('Y-m-d H:i:s.v\Z'),
            'payload' => ['context' => ['user' => $user === null ? [] : ['id' => $user]]],
        ]);
    };

    $record('1.0.0', 'production', 'u1', $now->copy()->subDays(3));
    $record('1.1.0', 'production', 'u1', $now->copy()->subHours(5));
    $record('1.1.0', 'production', 'u2', $now->copy()->subHours(4));
    $record('1.1.0', 'production', null, $now->copy()->subHours(3));
    $record('1.1.0', 'staging', 'u9', $now->copy()->subHours(2));
    $record('0.9.0', 'production', 'u1', $now->copy()->subDays(60)); // outside the window
    $project->issues()->create(['fingerprint' => 'n1', 'type' => 'E', 'release' => '1.1.0', 'environment' => 'production']);
    Deploy::create(['project_id' => $project->id, 'release' => '1.1.0', 'environment' => 'production', 'deployed_at' => $now->copy()->subHours(10)]);

    $rows = collect(app(ReleaseHealth::class)->releases($project->id, null, 30, $now));
    $prod = $rows->first(fn ($r) => $r['release'] === '1.1.0' && $r['environment'] === 'production');

    expect($rows->pluck('release')->unique()->sort()->values()->all())->toBe(['1.0.0', '1.1.0'])
        ->and($prod['events'])->toBe(3)
        ->and($prod['users'])->toBe(2)
        ->and($prod['new_issues'])->toBe(1)
        ->and($prod['errors_per_hour'])->toBe(0.3)   // 3 events over the 10 h since the deploy
        ->and($prod['adoption_24h'])->toBe(100.0)
        ->and($prod['deployed_at'])->not->toBeNull()
        ->and($prod['crash_free_rate'])->toBeNull()
        ->and($prod['sessions_available'])->toBeFalse();

    expect(app(ReleaseHealth::class)->releases($project->id, 'staging', 30, $now))->toHaveCount(1)
        ->and(app(ReleaseHealth::class)->forRelease($project->id, '1.1.0')['events'])->toBe(4);
});
