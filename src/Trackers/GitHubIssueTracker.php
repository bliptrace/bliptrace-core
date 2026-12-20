<?php

declare(strict_types=1);

namespace Bliptrace\Core\Trackers;

use Bliptrace\Core\Contracts\IssueTrackerProvider;
use Bliptrace\Core\Models\TrackerConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * GitHub Issues over the REST API with a fine-grained personal access token
 * (Issues: read & write on the one repository). Settings: owner, repo.
 * Inbound: the repository webhook ("Issues" events), signed X-Hub-Signature-256.
 */
class GitHubIssueTracker implements IssueTrackerProvider
{
    public function __construct(private readonly string $apiUrl = 'https://api.github.com') {}

    public function test(TrackerConnection $connection): void
    {
        $response = $this->send($connection, fn (PendingRequest $http) => $http->get($this->repoPath($connection)));

        if (! ($response->json('has_issues') ?? true)) {
            throw new TrackerException('Issues are turned off for this repository.');
        }
    }

    public function createTicket(TrackerConnection $connection, string $title, string $body): TrackerTicket
    {
        $response = $this->send($connection, fn (PendingRequest $http) => $http->post($this->repoPath($connection).'/issues', [
            'title' => $title,
            'body' => $body,
        ]));

        $number = $response->json('number');
        if (! is_int($number)) {
            throw new TrackerException('GitHub did not return an issue number.');
        }

        return new TrackerTicket((string) $number, (string) $response->json('html_url'));
    }

    public function setClosed(TrackerConnection $connection, string $externalId, bool $closed): void
    {
        $this->send($connection, fn (PendingRequest $http) => $http->patch($this->repoPath($connection).'/issues/'.rawurlencode($externalId), [
            'state' => $closed ? 'closed' : 'open',
            'state_reason' => $closed ? 'completed' : 'reopened',
        ]));
    }

    public function verifyWebhook(TrackerConnection $connection, array $headers, string $body): bool
    {
        return Signature::valid($connection->webhook_secret, $body, $headers['x-hub-signature-256'] ?? null);
    }

    public function parseWebhook(TrackerConnection $connection, array $headers, string $body): ?TrackerWebhook
    {
        $event = $headers['x-github-event'] ?? '';
        $payload = json_decode($body, true);

        if ($event !== 'issues' || ! is_array($payload)) {
            return null;
        }

        $action = $payload['action'] ?? null;
        $number = $payload['issue']['number'] ?? null;
        $repository = strtolower((string) ($payload['repository']['full_name'] ?? ''));
        $expected = strtolower($connection->setting('owner').'/'.$connection->setting('repo'));

        if (! in_array($action, ['closed', 'reopened'], true) || ! is_int($number) || $repository !== $expected) {
            return null;
        }

        return new TrackerWebhook(
            deliveryId: (string) ($headers['x-github-delivery'] ?? hash('sha256', $body)),
            event: 'issues.'.$action,
            externalId: (string) $number,
            closed: $action === 'closed',
        );
    }

    private function repoPath(TrackerConnection $connection): string
    {
        $owner = $connection->setting('owner');
        $repo = $connection->setting('repo');

        if ($owner === '' || $repo === '') {
            throw new TrackerException('Set the GitHub owner and repository.');
        }

        return '/repos/'.rawurlencode($owner).'/'.rawurlencode($repo);
    }

    /** @param  callable(PendingRequest):Response  $call */
    private function send(TrackerConnection $connection, callable $call): Response
    {
        $token = $connection->credential('token');
        if ($token === '') {
            throw new TrackerException('Add a GitHub token.');
        }

        $http = Http::baseUrl($this->apiUrl)
            ->withToken($token)
            ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28'])
            ->accept('application/vnd.github+json')
            ->asJson()
            ->connectTimeout(5)
            ->timeout(15);

        try {
            $response = $call($http);
        } catch (ConnectionException) {
            throw new TrackerException('Could not reach GitHub.');
        }

        if ($response->failed()) {
            throw new TrackerException(match ($response->status()) {
                401 => 'GitHub rejected the token.',
                403 => 'The token lacks Issues read & write access on this repository.',
                404 => 'Repository or issue not found (or the token cannot see it).',
                410 => 'Issues are turned off for this repository.',
                default => 'GitHub returned HTTP '.$response->status().'.',
            });
        }

        return $response;
    }
}
