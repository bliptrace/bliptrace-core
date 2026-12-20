<?php

declare(strict_types=1);

use Bliptrace\Core\Enums\TrackerProvider;
use Bliptrace\Core\Models\TrackerConnection;
use Bliptrace\Core\Trackers\GitHubIssueTracker;
use Bliptrace\Core\Trackers\JiraIssueTracker;
use Bliptrace\Core\Trackers\LinearIssueTracker;
use Bliptrace\Core\Trackers\Signature;
use Bliptrace\Core\Trackers\TrackerException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
});

function connectionFor(TrackerProvider $provider, array $settings, array $credentials): TrackerConnection
{
    return new TrackerConnection([
        'provider' => $provider, 'settings' => $settings, 'credentials' => $credentials,
        'webhook_secret' => 'whsec', 'enabled' => true,
    ]);
}

it('creates, closes and reopens GitHub issues', function (): void {
    Http::fake([
        'api.github.com/repos/acme/shop/issues' => Http::response(['number' => 7, 'html_url' => 'https://github.com/acme/shop/issues/7'], 201),
        'api.github.com/repos/acme/shop/issues/7' => Http::response(['number' => 7]),
    ]);
    $c = connectionFor(TrackerProvider::GitHub, ['owner' => 'acme', 'repo' => 'shop'], ['token' => 'pat']);
    $gh = new GitHubIssueTracker;

    $ticket = $gh->createTicket($c, 'T', 'B');
    $gh->setClosed($c, '7', true);

    expect($ticket->externalId)->toBe('7')->and($ticket->url)->toBe('https://github.com/acme/shop/issues/7');
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->hasHeader('Authorization', 'Bearer pat') && $r['title'] === 'T');
    Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r['state'] === 'closed' && $r['state_reason'] === 'completed');
});

it('turns GitHub errors into safe messages', function (): void {
    Http::fake(['*' => Http::response(['message' => 'Bad credentials'], 401)]);
    $c = connectionFor(TrackerProvider::GitHub, ['owner' => 'acme', 'repo' => 'shop'], ['token' => 'pat']);

    (new GitHubIssueTracker)->test($c);
})->throws(TrackerException::class, 'GitHub rejected the token.');

it('reads only close/reopen events for the connected GitHub repository', function (): void {
    $c = connectionFor(TrackerProvider::GitHub, ['owner' => 'Acme', 'repo' => 'shop'], ['token' => 'pat']);
    $gh = new GitHubIssueTracker;
    $payload = fn (string $action, string $repo) => json_encode(['action' => $action, 'issue' => ['number' => 7], 'repository' => ['full_name' => $repo]]);
    $headers = ['x-github-event' => 'issues', 'x-github-delivery' => 'abc'];

    $closed = $gh->parseWebhook($c, $headers, $payload('closed', 'acme/shop'));
    expect($closed?->closed)->toBeTrue()->and($closed?->externalId)->toBe('7')->and($closed?->deliveryId)->toBe('abc')
        ->and($gh->parseWebhook($c, $headers, $payload('reopened', 'acme/shop'))?->closed)->toBeFalse()
        ->and($gh->parseWebhook($c, $headers, $payload('labeled', 'acme/shop')))->toBeNull()
        ->and($gh->parseWebhook($c, $headers, $payload('closed', 'evil/shop')))->toBeNull()
        ->and($gh->parseWebhook($c, ['x-github-event' => 'push'], $payload('closed', 'acme/shop')))->toBeNull();

    $body = $payload('closed', 'acme/shop');
    expect($gh->verifyWebhook($c, ['x-hub-signature-256' => Signature::sign('whsec', $body)], $body))->toBeTrue()
        ->and($gh->verifyWebhook($c, ['x-hub-signature-256' => Signature::sign('other', $body)], $body))->toBeFalse();
});

it('creates Jira issues and transitions them by status category', function (): void {
    Http::fake([
        'acme.atlassian.net/rest/api/3/issue' => Http::response(['key' => 'OPS-42'], 201),
        'acme.atlassian.net/rest/api/3/issue/OPS-42/transitions' => Http::sequence()
            ->push(['transitions' => [
                ['id' => '11', 'to' => ['statusCategory' => ['key' => 'indeterminate']]],
                ['id' => '31', 'to' => ['statusCategory' => ['key' => 'done']]],
            ]])
            ->push([], 204),
    ]);
    $c = connectionFor(TrackerProvider::Jira, ['site_url' => 'https://acme.atlassian.net', 'project_key' => 'OPS', 'issue_type' => 'Bug'], ['email' => 'ops@acme.test', 'api_token' => 'tok']);
    $jira = new JiraIssueTracker;

    $ticket = $jira->createTicket($c, 'Title', "Line 1\nLine 2");
    $jira->setClosed($c, 'OPS-42', true);

    expect($ticket->externalId)->toBe('OPS-42')->and($ticket->url)->toBe('https://acme.atlassian.net/browse/OPS-42');
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/rest/api/3/issue')
        && $r['fields']['project']['key'] === 'OPS'
        && $r['fields']['description']['type'] === 'doc'
        && count($r['fields']['description']['content']) === 2);
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && ($r['transition']['id'] ?? null) === '31');
});

it('refuses a Jira site that is not an Atlassian Cloud URL', function (): void {
    $c = connectionFor(TrackerProvider::Jira, ['site_url' => 'http://169.254.169.254', 'project_key' => 'OPS'], ['email' => 'e', 'api_token' => 't']);

    (new JiraIssueTracker)->test($c);
})->throws(TrackerException::class, 'atlassian.net');

it('reads Jira status-category changes for the connected project only', function (): void {
    $c = connectionFor(TrackerProvider::Jira, ['site_url' => 'https://acme.atlassian.net', 'project_key' => 'OPS'], ['email' => 'e', 'api_token' => 't']);
    $jira = new JiraIssueTracker;
    $payload = fn (string $key, string $cat) => json_encode([
        'webhookEvent' => 'jira:issue_updated',
        'issue' => ['key' => $key, 'fields' => ['status' => ['statusCategory' => ['key' => $cat]]]],
    ]);

    expect($jira->parseWebhook($c, ['x-atlassian-webhook-identifier' => 'w1'], $payload('OPS-42', 'done'))?->closed)->toBeTrue()
        ->and($jira->parseWebhook($c, [], $payload('OPS-42', 'new'))?->closed)->toBeFalse()
        ->and($jira->parseWebhook($c, [], $payload('HR-1', 'done')))->toBeNull();

    $body = $payload('OPS-42', 'done');
    expect($jira->verifyWebhook($c, ['x-hub-signature' => Signature::sign('whsec', $body)], $body))->toBeTrue()
        ->and($jira->verifyWebhook($c, ['x-hub-signature' => 'sha256=nope'], $body))->toBeFalse();
});

function linearConnection(): TrackerConnection
{
    return connectionFor(TrackerProvider::Linear, ['team_key' => 'ENG'], ['api_key' => 'lin_api_key']);
}

it('creates Linear issues in the configured team', function (): void {
    Http::fake(['api.linear.app/graphql' => Http::sequence()
        ->push(['data' => ['teams' => ['nodes' => [['id' => 'team-1']]]]])
        ->push(['data' => ['issueCreate' => ['success' => true, 'issue' => ['identifier' => 'ENG-12', 'url' => 'https://linear.app/acme/issue/ENG-12/x']]]]),
    ]);

    $ticket = (new LinearIssueTracker)->createTicket(linearConnection(), 'Title', 'Body');

    expect($ticket->externalId)->toBe('ENG-12')->and($ticket->url)->toBe('https://linear.app/acme/issue/ENG-12/x');
    Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'lin_api_key') && ($r['variables']['key'] ?? null) === 'ENG');
    Http::assertSent(fn (Request $r) => ($r['variables']['input'] ?? null) === ['teamId' => 'team-1', 'title' => 'Title', 'description' => 'Body']);
});

it('closes and reopens Linear issues through the team workflow state types', function (): void {
    $states = ['data' => ['team' => ['states' => ['nodes' => [
        ['id' => 's-done-2', 'type' => 'completed', 'position' => 5],
        ['id' => 's-todo', 'type' => 'unstarted', 'position' => 1],
        ['id' => 's-done', 'type' => 'completed', 'position' => 4],
        ['id' => 's-back', 'type' => 'backlog', 'position' => 0],
    ]]]]];
    $team = ['data' => ['teams' => ['nodes' => [['id' => 'team-1']]]]];
    $ok = ['data' => ['issueUpdate' => ['success' => true]]];
    Http::fake(['api.linear.app/graphql' => Http::sequence()->push($team)->push($states)->push($ok)->push($team)->push($states)->push($ok)]);
    $linear = new LinearIssueTracker;

    $linear->setClosed(linearConnection(), 'ENG-12', true);
    $linear->setClosed(linearConnection(), 'ENG-12', false);

    $updates = collect(Http::recorded())->map(fn ($pair) => $pair[0]['variables'] ?? [])->filter(fn ($v) => isset($v['input']['stateId']))->values();
    expect($updates->pluck('input.stateId')->all())->toBe(['s-done', 's-todo'])
        ->and($updates->pluck('id')->all())->toBe(['ENG-12', 'ENG-12']);
});

it('turns Linear errors into safe messages', function (): void {
    Http::fake(['api.linear.app/graphql' => Http::response(['errors' => [['message' => 'x', 'extensions' => ['code' => 'AUTHENTICATION_ERROR']]]], 400)]);

    (new LinearIssueTracker)->test(linearConnection());
})->throws(TrackerException::class, 'Linear rejected the API key.');

it('refuses a Linear team the key cannot see', function (): void {
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['teams' => ['nodes' => []]]])]);

    (new LinearIssueTracker)->test(linearConnection());
})->throws(TrackerException::class, 'Linear team ENG not found');

it('reads Linear workflow-state changes for the connected team only', function (): void {
    $c = linearConnection();
    $linear = new LinearIssueTracker;
    $payload = fn (string $identifier, string $type, array $updatedFrom = ['stateId' => 'old']) => json_encode([
        'action' => 'update', 'type' => 'Issue', 'updatedFrom' => $updatedFrom,
        'data' => ['identifier' => $identifier, 'state' => ['type' => $type]],
        'webhookTimestamp' => now()->getTimestampMs(),
    ]);

    $closed = $linear->parseWebhook($c, ['linear-delivery' => 'd1'], $payload('ENG-12', 'completed'));
    expect($closed?->closed)->toBeTrue()->and($closed?->externalId)->toBe('ENG-12')->and($closed?->deliveryId)->toBe('d1')
        ->and($linear->parseWebhook($c, [], $payload('ENG-12', 'canceled'))?->closed)->toBeTrue()
        ->and($linear->parseWebhook($c, [], $payload('ENG-12', 'started'))?->closed)->toBeFalse()
        ->and($linear->parseWebhook($c, [], $payload('OPS-1', 'completed')))->toBeNull()
        ->and($linear->parseWebhook($c, [], $payload('ENG-12', 'completed', ['title' => 'old'])))->toBeNull();

    // Without an identifier, it is built from the team key and number.
    $noIdentifier = json_encode(['action' => 'update', 'type' => 'Issue', 'updatedFrom' => ['stateId' => 'x'],
        'data' => ['number' => 7, 'team' => ['key' => 'ENG'], 'state' => ['type' => 'completed']]]);
    expect($linear->parseWebhook($c, [], $noIdentifier)?->externalId)->toBe('ENG-7');
});

it('verifies the Linear signature and refuses stale deliveries', function (): void {
    $c = linearConnection();
    $linear = new LinearIssueTracker;
    $body = fn (int $ms) => json_encode(['action' => 'update', 'type' => 'Issue', 'webhookTimestamp' => $ms]);

    $fresh = $body(now()->getTimestampMs());
    $stale = $body(now()->subMinutes(10)->getTimestampMs());

    expect($linear->verifyWebhook($c, ['linear-signature' => hash_hmac('sha256', $fresh, 'whsec')], $fresh))->toBeTrue()
        ->and($linear->verifyWebhook($c, ['linear-signature' => hash_hmac('sha256', $fresh, 'other')], $fresh))->toBeFalse()
        ->and($linear->verifyWebhook($c, [], $fresh))->toBeFalse()
        ->and($linear->verifyWebhook($c, ['linear-signature' => hash_hmac('sha256', $stale, 'whsec')], $stale))->toBeFalse();
});
