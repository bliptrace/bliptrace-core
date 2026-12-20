<?php

declare(strict_types=1);

use Bliptrace\Core\Actions\MaintainLogPartitions;
use Bliptrace\Core\Actions\PurgeProject;
use Bliptrace\Core\Logs\LogStore;
use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\Project;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function logPartitions(): array
{
    return array_column(DB::select(
        "SELECT c.relname FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid
         WHERE i.inhparent = 'log_records'::regclass ORDER BY c.relname"
    ), 'relname');
}

function logProject(): Project
{
    $account = Account::create(['name' => 'Acme']);

    return Project::create(['account_id' => $account->id, 'name' => 'Web '.uniqid()]);
}

it('migrates a partitioned log table with the current + next two months and a default', function (): void {
    $now = CarbonImmutable::now('UTC')->startOfMonth();

    expect(logPartitions())->toEqualCanonicalizing([
        'log_records_default',
        'log_records_'.$now->format('Y_m'),
        'log_records_'.$now->addMonth()->format('Y_m'),
        'log_records_'.$now->addMonths(2)->format('Y_m'),
    ]);
});

it('drops partitions past retention, deletes leftover expired rows and keeps fresh ones', function (): void {
    config(['bliptrace.logs.retention_days' => 14]);
    $store = app(LogStore::class);
    $project = logProject();
    $later = CarbonImmutable::now('UTC')->startOfMonth()->addMonths(2)->addDays(20);

    $old = $store->record(['project_id' => $project->id, 'logged_at' => $later->subDays(15)->toIso8601String(), 'message' => 'old']);
    $fresh = $store->record(['project_id' => $project->id, 'logged_at' => $later->subDays(13)->toIso8601String(), 'message' => 'fresh']);

    $result = app(MaintainLogPartitions::class)($later);

    expect($result['dropped'])->toContain('log_records_'.CarbonImmutable::now('UTC')->format('Y_m'))
        ->and(DB::table('log_records')->pluck('uuid')->all())->toBe([$fresh])
        ->and($old)->not->toBe($fresh);
});

it('reports without changing anything on a dry run, and is idempotent', function (): void {
    $action = app(MaintainLogPartitions::class);
    $before = logPartitions();

    expect($action(dryRun: true)['dry_run'])->toBeTrue()
        ->and(logPartitions())->toBe($before)
        ->and($action()['created'])->toBe([]);
});

it('schedules the maintenance command daily', function (): void {
    $events = collect(app(Schedule::class)->events())->map(fn ($e) => $e->command);

    expect($events->contains(fn ($c) => str_contains((string) $c, 'bliptrace:logs:maintain')))->toBeTrue();
});

it('searches one project by window, level, text, attribute and request id, newest first', function (): void {
    $store = app(LogStore::class);
    $project = logProject();
    $other = logProject();
    $t = CarbonImmutable::now('UTC')->subMinutes(30);

    $store->record(['project_id' => $project->id, 'logged_at' => $t->toIso8601String(), 'level' => 'info', 'message' => 'User signed in', 'attributes' => ['http.method' => 'POST'], 'request_id' => 'req-1']);
    $store->record(['project_id' => $project->id, 'logged_at' => $t->addMinute()->toIso8601String(), 'level' => 'error', 'message' => 'Payment 100% FAILED', 'attributes' => ['http.method' => 'GET'], 'request_id' => 'req-2']);
    $store->record(['project_id' => $project->id, 'logged_at' => $t->subDays(3)->toIso8601String(), 'level' => 'error', 'message' => 'too old for the window']);
    $store->record(['project_id' => $other->id, 'logged_at' => $t->toIso8601String(), 'level' => 'error', 'message' => 'another tenant']);

    $from = $t->subHour();
    $to = $t->addHour();

    expect(array_map(fn ($r) => $r->message, $store->search($project->id, $from, $to)))->toBe(['Payment 100% FAILED', 'User signed in'])
        ->and($store->search($project->id, $from, $to, ['levels' => ['error']]))->toHaveCount(1)
        ->and($store->search($project->id, $from, $to, ['search' => 'payment 100%']))->toHaveCount(1)
        ->and($store->search($project->id, $from, $to, ['search' => '_%']))->toHaveCount(0)
        ->and($store->search($project->id, $from, $to, ['attribute_key' => 'http.method', 'attribute_value' => 'POST'])[0]->message)->toBe('User signed in')
        ->and($store->search($project->id, $from, $to, ['request_id' => 'req-2'])[0]->attributes)->toBe(['http.method' => 'GET'])
        ->and($store->search($project->id, $from, $to, limit: 1, before: $t->addMinute()))->toHaveCount(1)
        ->and($store->levelCounts($project->id, $from, $to))->toEqualCanonicalizing(['info' => 1, 'error' => 1]);
});

it('refuses attribute keys outside the allowed characters', function (): void {
    app(LogStore::class)->search(1, now()->subHour(), now(), ['attribute_key' => "a') or 1=1 --"]);
})->throws(InvalidArgumentException::class);

it('finds one record only within its own project', function (): void {
    $store = app(LogStore::class);
    $project = logProject();
    $other = logProject();
    $uuid = $store->record(['project_id' => $project->id, 'message' => 'hello']);

    expect($store->find($project->id, $uuid, now()->subHour(), now()->addMinute())?->message)->toBe('hello')
        ->and($store->find($other->id, $uuid, now()->subHour(), now()->addMinute()))->toBeNull()
        ->and($store->find($project->id, 'not-a-uuid', now()->subHour(), now()))->toBeNull();
});

it('purges a project\'s log records with the project', function (): void {
    $project = logProject();
    $keep = logProject();
    app(LogStore::class)->record(['project_id' => $project->id, 'message' => 'gone']);
    app(LogStore::class)->record(['project_id' => $keep->id, 'message' => 'kept']);

    app(PurgeProject::class)($project);

    expect(DB::table('log_records')->pluck('message')->all())->toBe(['kept']);
});
