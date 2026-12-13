<?php

declare(strict_types=1);

use Bliptrace\Core\Alerting\AlertConditions;
use Bliptrace\Core\Alerting\AlertDispatcher;
use Bliptrace\Core\Contracts\IssueStore;
use Bliptrace\Core\Contracts\Notifier;
use Bliptrace\Core\Contracts\OccurrenceWriter;
use Bliptrace\Core\Enums\IssueStatus;
use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\Issue;
use Bliptrace\Core\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::fake();
    $account = Account::create(['name' => 'DevHub']);
    $this->project = $account->projects()->create(['name' => 'P']);
    $this->project->alertRules()->create([
        'channel' => 'webhook',
        'target' => ['url' => 'https://hooks.test/alert'],
        'enabled' => true,
    ]);
    $this->store = app(IssueStore::class);
    $this->dispatcher = app(AlertDispatcher::class);
});

it('throws on an unknown channel', function (): void {
    expect(fn () => app(Notifier::class)->notify('carrier-pigeon', []))
        ->toThrow(InvalidArgumentException::class);
});

it('alerts on a new issue and notifies enabled rules', function (): void {
    $issue = $this->store->upsert($this->project->id, 'fp', ['type' => 'E', 'message' => 'boom']);
    $event = $this->dispatcher->dispatchFor($issue, $issue->wasRecentlyCreated, $issue->justRegressed);

    expect($event)->toBe('new_issue');
    Http::assertSent(fn ($r) => $r->url() === 'https://hooks.test/alert');
});

it('does NOT alert on a recurring occurrence (smart grouping)', function (): void {
    $this->store->upsert($this->project->id, 'fp', ['type' => 'E']);
    $again = $this->store->upsert($this->project->id, 'fp', ['type' => 'E']);

    $event = $this->dispatcher->dispatchFor($again, $again->wasRecentlyCreated, $again->justRegressed);
    expect($event)->toBeNull();
});

it('alerts on a regression', function (): void {
    $issue = $this->store->upsert($this->project->id, 'fp', ['type' => 'E']);
    $this->store->setStatus($issue->uuid, IssueStatus::Resolved);
    $reopened = $this->store->upsert($this->project->id, 'fp', ['type' => 'E']);

    $event = $this->dispatcher->dispatchFor($reopened, $reopened->wasRecentlyCreated, $reopened->justRegressed);
    expect($event)->toBe('regression');
});

/** Record $n occurrences of $issue, $minutesAgo minutes in the past. */
function occurrences(Issue $issue, int $n, int $minutesAgo = 1): void
{
    $writer = app(OccurrenceWriter::class);
    for ($i = 0; $i < $n; $i++) {
        $writer->record([
            'event_id' => (string) Str::uuid(),
            'project_id' => $issue->project_id,
            'issue_uuid' => $issue->uuid,
            'fingerprint' => $issue->fingerprint,
            'occurred_at' => now()->subMinutes($minutesAgo)->toIso8601String(),
        ]);
    }
}

function spikeRule(Project $project, array $conditions): void
{
    $project->alertRules()->create([
        'channel' => 'webhook',
        'target' => ['url' => 'https://hooks.test/spike'],
        'enabled' => true,
        'conditions' => $conditions,
    ]);
}

it('fires a spike rule when the threshold is reached inside the window (#24)', function (): void {
    spikeRule($this->project, ['threshold' => 5, 'window_minutes' => 10]);
    $issue = $this->store->upsert($this->project->id, 'spike', ['type' => 'E']);
    occurrences($issue, 5);

    // A recurring occurrence (not new/regression) whose windowed count hits the threshold.
    $event = $this->dispatcher->dispatchFor($issue->fresh(), false, false);

    expect($event)->toBe('threshold');
    Http::assertSent(fn ($r) => $r->url() === 'https://hooks.test/spike'
        && str_contains((string) $r['message'], 'Spike (5+ occurrences in 10 min)'));
});

it('does not fire a spike rule before the threshold (#24)', function (): void {
    spikeRule($this->project, ['threshold' => 5]);
    $issue = $this->store->upsert($this->project->id, 'spike', ['type' => 'E']);
    occurrences($issue, 3);

    expect($this->dispatcher->dispatchFor($issue->fresh(), false, false))->toBeNull();
});

it('fires a spike rule past the threshold, not only at it', function (): void {
    spikeRule($this->project, ['threshold' => 5]);
    $issue = $this->store->upsert($this->project->id, 'spike', ['type' => 'E']);
    occurrences($issue, 9);

    expect($this->dispatcher->dispatchFor($issue->fresh(), false, false))->toBe('threshold');
});

it('ignores occurrences older than the spike window', function (): void {
    spikeRule($this->project, ['threshold' => 5, 'window_minutes' => 10]);
    $issue = $this->store->upsert($this->project->id, 'spike', ['type' => 'E']);
    occurrences($issue, 4);
    occurrences($issue, 20, minutesAgo: 30);

    expect($this->dispatcher->dispatchFor($issue->fresh(), false, false))->toBeNull();
});

it('holds a spike rule back for its cooldown so a sustained spike alerts once', function (): void {
    spikeRule($this->project, ['threshold' => 2, 'window_minutes' => 10]);
    $issue = $this->store->upsert($this->project->id, 'spike', ['type' => 'E']);
    occurrences($issue, 3);

    expect($this->dispatcher->dispatchFor($issue->fresh(), false, false))->toBe('threshold')
        ->and($this->dispatcher->dispatchFor($issue->fresh(), false, false))->toBeNull();

    $this->travel(11)->minutes();
    occurrences($issue, 3);

    expect($this->dispatcher->dispatchFor($issue->fresh(), false, false))->toBe('threshold');
});

it('does not fire spike rules for a brand-new issue below the threshold', function (): void {
    $this->project->alertRules()->delete();
    spikeRule($this->project, ['threshold' => 5]);
    $issue = $this->store->upsert($this->project->id, 'spike', ['type' => 'E']);
    occurrences($issue, 1);

    expect($this->dispatcher->dispatchFor($issue->fresh(), true, false))->toBeNull();
});

it('only fires a rule for issues matching its level, environment and release filters', function (): void {
    $this->project->alertRules()->delete();
    $this->project->alertRules()->create([
        'channel' => 'webhook',
        'target' => ['url' => 'https://hooks.test/prod'],
        'enabled' => true,
        'conditions' => ['levels' => ['Error', 'fatal'], 'environments' => ['production'], 'releases' => []],
    ]);

    $staging = $this->store->upsert($this->project->id, 'a', ['type' => 'E', 'level' => 'error', 'environment' => 'staging']);
    $warning = $this->store->upsert($this->project->id, 'b', ['type' => 'E', 'level' => 'warning', 'environment' => 'production']);
    $match = $this->store->upsert($this->project->id, 'c', ['type' => 'E', 'level' => 'error', 'environment' => 'production']);

    expect($this->dispatcher->dispatchFor($staging, true, false))->toBeNull()
        ->and($this->dispatcher->dispatchFor($warning, true, false))->toBeNull()
        ->and($this->dispatcher->dispatchFor($match, true, false))->toBe('new_issue');
});

it('filters regressions by release', function (): void {
    $this->project->alertRules()->delete();
    $this->project->alertRules()->create([
        'channel' => 'webhook',
        'target' => ['url' => 'https://hooks.test/rel'],
        'enabled' => true,
        'conditions' => ['releases' => ['app@2.0.0']],
    ]);
    $old = $this->store->upsert($this->project->id, 'a', ['type' => 'E', 'release' => 'app@1.0.0']);
    $new = $this->store->upsert($this->project->id, 'b', ['type' => 'E', 'release' => 'app@2.0.0']);

    expect($this->dispatcher->dispatchFor($old, false, true))->toBeNull()
        ->and($this->dispatcher->dispatchFor($new, false, true))->toBe('regression');
});

it('parses and clamps alert conditions', function (): void {
    $c = AlertConditions::fromArray([
        'levels' => 'Error, fatal,,error',
        'environments' => ['production', 7, ['x'], ''],
        'threshold' => '0',
        'window_minutes' => 999999,
    ]);

    expect($c->levels)->toBe(['error', 'fatal'])
        ->and($c->environments)->toBe(['production', '7'])
        ->and($c->isSpike())->toBeFalse()
        ->and($c->windowMinutes)->toBe(AlertConditions::MAX_WINDOW_MINUTES)
        ->and(AlertConditions::fromArray(null)->windowMinutes)->toBe(60)
        ->and(AlertConditions::fromArray(['threshold' => 3, 'window_minutes' => 5])->cooldown())->toBe(5)
        ->and(AlertConditions::fromArray(['threshold' => 3, 'cooldown_minutes' => 30])->cooldown())->toBe(30);
});
