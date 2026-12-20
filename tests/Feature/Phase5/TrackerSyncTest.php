<?php

declare(strict_types=1);

use Bliptrace\Core\Actions\CreateTrackerTicket;
use Bliptrace\Core\Actions\HandleTrackerWebhook;
use Bliptrace\Core\Actions\RecordOccurrence;
use Bliptrace\Core\Actions\SaveTrackerConnection;
use Bliptrace\Core\Actions\SetIssueStatus;
use Bliptrace\Core\Actions\TestTrackerConnection;
use Bliptrace\Core\Enums\IssueStatus;
use Bliptrace\Core\Enums\TrackerProvider;
use Bliptrace\Core\Jobs\CreateTrackerTicketJob;
use Bliptrace\Core\Jobs\SyncTrackerTicket;
use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\Issue;
use Bliptrace\Core\Models\Project;
use Bliptrace\Core\Models\TrackerConnection;
use Bliptrace\Core\Models\TrackerEvent;
use Bliptrace\Core\Models\TrackerLink;
use Bliptrace\Core\Trackers\ArrayIssueTracker;
use Bliptrace\Core\Trackers\InvalidWebhookSignature;
use Bliptrace\Core\Trackers\Signature;
use Bliptrace\Core\Trackers\TrackerException;
use Bliptrace\Core\Trackers\TrackerRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    $this->tracker = new ArrayIssueTracker;
    app()->instance(TrackerRegistry::class, new TrackerRegistry(['github' => $this->tracker, 'jira' => $this->tracker, 'linear' => $this->tracker]));
});

function trackerProject(string $name = 'P'): Project
{
    return Account::create(['name' => 'Acct '.$name])->projects()->create(['name' => $name]);
}

function githubConnection(Project $project, array $extra = []): TrackerConnection
{
    return app(SaveTrackerConnection::class)(
        $project,
        TrackerProvider::GitHub,
        ['owner' => 'acme', 'repo' => 'shop'],
        ['token' => 'github_pat_secret'],
        ...$extra,
    );
}

function signedHeaders(TrackerConnection $connection, string $body): array
{
    return ['x-hub-signature-256' => Signature::sign($connection->webhook_secret, $body)];
}

it('stores credentials encrypted, hides them, and keeps them when left blank on update', function (): void {
    $project = trackerProject();
    $connection = githubConnection($project);

    $raw = DB::table('tracker_connections')->where('id', $connection->id)->first();
    expect($raw->credentials)->not->toContain('github_pat_secret')
        ->and($raw->webhook_secret)->not->toBe($connection->webhook_secret)
        ->and($connection->toArray())->not->toHaveKeys(['credentials', 'webhook_secret'])
        ->and(strlen($connection->webhook_secret))->toBe(40);

    $updated = app(SaveTrackerConnection::class)($project, TrackerProvider::GitHub, ['owner' => 'acme', 'repo' => 'api'], ['token' => '']);

    expect($updated->id)->toBe($connection->id)
        ->and($updated->credential('token'))->toBe('github_pat_secret')
        ->and($updated->setting('repo'))->toBe('api');
});

it('creates a scrubbed ticket once and links it', function (): void {
    $project = trackerProject();
    $connection = githubConnection($project);
    $issue = $project->issues()->create([
        'fingerprint' => 'fp', 'type' => 'QueryException', 'message' => 'Duplicate key for jane@example.com',
        'environment' => 'production', 'release' => '1.2.0',
    ]);

    $link = app(CreateTrackerTicket::class)($issue, $connection, 'https://app.test/issues/'.$issue->uuid);
    $again = app(CreateTrackerTicket::class)($issue->fresh(), $connection);

    expect($again->id)->toBe($link->id)
        ->and($this->tracker->created)->toHaveCount(1)
        ->and($link->external_url)->toBe('https://tracker.test/1')
        ->and($this->tracker->created[0]['title'])->not->toContain('jane@example.com')
        ->and($this->tracker->created[0]['body'])->not->toContain('jane@example.com')
        ->and($this->tracker->created[0]['body'])->toContain('https://app.test/issues/'.$issue->uuid)
        ->and($this->tracker->created[0]['body'])->toContain('Release: 1.2.0');
});

it('refuses a connection from another project', function (): void {
    $issue = trackerProject('A')->issues()->create(['fingerprint' => 'fp', 'type' => 'E']);
    $foreign = githubConnection(trackerProject('B'));

    app(CreateTrackerTicket::class)($issue, $foreign);
})->throws(InvalidArgumentException::class);

it('records a failed test on the connection', function (): void {
    $connection = githubConnection(trackerProject());
    $this->tracker->failWith = 'GitHub rejected the token.';

    expect(fn () => app(TestTrackerConnection::class)($connection))->toThrow(TrackerException::class);
    expect($connection->fresh()->last_error)->toBe('GitHub rejected the token.');

    $this->tracker->failWith = null;
    app(TestTrackerConnection::class)($connection);
    expect($connection->fresh()->last_error)->toBeNull();
});

it('closes the ticket when the issue is resolved and reopens it on regression', function (): void {
    $project = trackerProject();
    $connection = githubConnection($project);
    $issue = $project->issues()->create(['fingerprint' => 'fp', 'type' => 'E']);
    app(CreateTrackerTicket::class)($issue, $connection);

    app(SetIssueStatus::class)($issue, IssueStatus::Resolved);
    expect($this->tracker->stateChanges)->toBe([['external_id' => '1', 'closed' => true]])
        ->and(TrackerLink::first()->external_state)->toBe('closed');

    // Muting a resolved issue leaves the ticket closed.
    app(SetIssueStatus::class)($issue->fresh(), IssueStatus::Muted);
    expect($this->tracker->stateChanges)->toHaveCount(1);

    app(SetIssueStatus::class)($issue->fresh(), IssueStatus::Resolved);
    app(SetIssueStatus::class)($issue->fresh(), IssueStatus::Open);
    expect(end($this->tracker->stateChanges))->toBe(['external_id' => '1', 'closed' => false]);
});

it('queues the outbound sync instead of calling the tracker inline', function (): void {
    Bus::fake([SyncTrackerTicket::class]);
    $project = trackerProject();
    $issue = $project->issues()->create(['fingerprint' => 'fp', 'type' => 'E']);
    app(CreateTrackerTicket::class)($issue, githubConnection($project));

    app(SetIssueStatus::class)($issue, IssueStatus::Resolved);

    Bus::assertDispatched(SyncTrackerTicket::class);
    expect($this->tracker->stateChanges)->toBe([]);
});

it('resolves the issue from a signed webhook without echoing it back', function (): void {
    $project = trackerProject();
    $connection = githubConnection($project);
    $issue = $project->issues()->create(['fingerprint' => 'fp', 'type' => 'E']);
    app(CreateTrackerTicket::class)($issue, $connection);

    $body = json_encode(['delivery' => 'd-1', 'ticket' => '1', 'closed' => true]);
    $outcome = app(HandleTrackerWebhook::class)($connection, signedHeaders($connection, $body), $body);

    expect($outcome)->toBe('resolved')
        ->and($issue->fresh()->status)->toBe(IssueStatus::Resolved)
        ->and(TrackerLink::first()->external_state)->toBe('closed')
        ->and($this->tracker->stateChanges)->toBe([]); // no ping-pong

    // Redelivery is a no-op.
    expect(app(HandleTrackerWebhook::class)($connection, signedHeaders($connection, $body), $body))->toBe('duplicate')
        ->and(TrackerEvent::count())->toBe(1);

    // The webhook GitHub sends after OUR close is unchanged, not a second transition.
    app(SetIssueStatus::class)($issue->fresh(), IssueStatus::Open); // reopens ticket (outbound)
    $echo = json_encode(['delivery' => 'd-2', 'ticket' => '1', 'closed' => false]);
    expect(app(HandleTrackerWebhook::class)($connection, signedHeaders($connection, $echo), $echo))->toBe('unchanged')
        ->and($this->tracker->stateChanges)->toHaveCount(1);
});

it('reopens a resolved issue when its ticket is reopened', function (): void {
    $project = trackerProject();
    $connection = githubConnection($project);
    $issue = $project->issues()->create(['fingerprint' => 'fp', 'type' => 'E', 'status' => 'resolved']);
    app(CreateTrackerTicket::class)($issue, $connection);

    $body = json_encode(['delivery' => 'r-1', 'ticket' => '1', 'closed' => false]);

    expect(app(HandleTrackerWebhook::class)($connection, signedHeaders($connection, $body), $body))->toBe('reopened')
        ->and($issue->fresh()->status)->toBe(IssueStatus::Open);
});

it('refuses a bad signature and changes nothing', function (): void {
    $project = trackerProject();
    $connection = githubConnection($project);
    $issue = $project->issues()->create(['fingerprint' => 'fp', 'type' => 'E']);
    app(CreateTrackerTicket::class)($issue, $connection);

    $body = json_encode(['delivery' => 'x', 'ticket' => '1', 'closed' => true]);

    expect(fn () => app(HandleTrackerWebhook::class)($connection, ['x-hub-signature-256' => 'sha256=bad'], $body))
        ->toThrow(InvalidWebhookSignature::class);
    expect(fn () => app(HandleTrackerWebhook::class)($connection, [], $body))
        ->toThrow(InvalidWebhookSignature::class);

    expect($issue->fresh()->status)->toBe(IssueStatus::Open)
        ->and(TrackerEvent::count())->toBe(0);
});

it('never touches another project through its own ticket ids', function (): void {
    $a = trackerProject('A');
    $b = trackerProject('B');
    $connA = githubConnection($a);
    $connB = githubConnection($b);
    $issueB = $b->issues()->create(['fingerprint' => 'fp', 'type' => 'E']);
    app(CreateTrackerTicket::class)($issueB, $connB); // ticket "1" on B

    // A's (correctly signed) webhook for ticket "1" finds no link on A.
    $body = json_encode(['delivery' => 'a-1', 'ticket' => '1', 'closed' => true]);
    expect(app(HandleTrackerWebhook::class)($connA, signedHeaders($connA, $body), $body))->toBe('unlinked');

    // B's secret does not validate on A.
    expect(fn () => app(HandleTrackerWebhook::class)($connA, signedHeaders($connB, $body), $body))
        ->toThrow(InvalidWebhookSignature::class);

    expect($issueB->fresh()->status)->toBe(IssueStatus::Open);
});

it('auto-creates tickets for new issues that match the filter', function (): void {
    Bus::fake([CreateTrackerTicketJob::class]);
    $project = trackerProject();
    githubConnection($project, ['autoCreate' => true, 'autoCreateFilter' => ['environments' => ['production']]]);

    app(RecordOccurrence::class)($project->id, [
        'event_id' => (string) Str::uuid(), 'occurred_at' => now()->toIso8601String(), 'level' => 'error',
        'environment' => 'staging', 'runtime' => ['name' => 'php'], 'exception' => ['type' => 'StagingError', 'message' => 'x'],
    ]);
    Bus::assertNotDispatched(CreateTrackerTicketJob::class);

    app(RecordOccurrence::class)($project->id, [
        'event_id' => (string) Str::uuid(), 'occurred_at' => now()->toIso8601String(), 'level' => 'error',
        'environment' => 'production', 'runtime' => ['name' => 'php'], 'exception' => ['type' => 'ProdError', 'message' => 'y'],
    ]);
    Bus::assertDispatchedTimes(CreateTrackerTicketJob::class, 1);
});

it('saves a Linear connection with an upper-cased team key and an encrypted API key', function (): void {
    $connection = app(SaveTrackerConnection::class)(trackerProject(), TrackerProvider::Linear, ['team_key' => ' eng '], ['api_key' => 'lin_api_secret']);

    $raw = DB::table('tracker_connections')->where('id', $connection->id)->first();
    expect($connection->setting('team_key'))->toBe('ENG')
        ->and($connection->credential('api_key'))->toBe('lin_api_secret')
        ->and($raw->credentials)->not->toContain('lin_api_secret')
        ->and(TrackerProvider::Linear->label())->toBe('Linear');
});
