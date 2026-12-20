<?php

declare(strict_types=1);

use Bliptrace\Core\Enums\TrackerProvider;
use Bliptrace\Core\Models\TrackerConnection;
use Bliptrace\Core\Trackers\GitHubIssueTracker;
use Bliptrace\Core\Trackers\JiraIssueTracker;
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
