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
 * Jira Cloud REST v3 with an Atlassian account email + API token (basic auth).
 * Settings: site_url (https://acme.atlassian.net), project_key, issue_type.
 * Close/reopen picks the first available transition into the "done" (or "to do")
 * status category, so it works with custom workflows. Inbound: a Jira admin
 * webhook ("issue updated") with a secret, signed X-Hub-Signature.
 */
class JiraIssueTracker implements IssueTrackerProvider
{
    public function test(TrackerConnection $connection): void
    {
        $this->send($connection, fn (PendingRequest $http) => $http->get('/rest/api/3/project/'.rawurlencode($this->projectKey($connection))));
    }

    public function createTicket(TrackerConnection $connection, string $title, string $body): TrackerTicket
    {
        $response = $this->send($connection, fn (PendingRequest $http) => $http->post('/rest/api/3/issue', [
            'fields' => [
                'project' => ['key' => $this->projectKey($connection)],
                'issuetype' => ['name' => $connection->setting('issue_type') ?: 'Bug'],
                'summary' => mb_substr($title, 0, 250),
                'description' => self::document($body),
            ],
        ]));

        $key = $response->json('key');
        if (! is_string($key) || $key === '') {
            throw new TrackerException('Jira did not return an issue key.');
        }

        return new TrackerTicket($key, $this->siteUrl($connection).'/browse/'.$key);
    }

    public function setClosed(TrackerConnection $connection, string $externalId, bool $closed): void
    {
        $path = '/rest/api/3/issue/'.rawurlencode($externalId).'/transitions';
        $transitions = $this->send($connection, fn (PendingRequest $http) => $http->get($path))->json('transitions') ?? [];

        // Reopen prefers "To Do" (new), then any in-progress status.
        $wanted = $closed ? ['done'] : ['new', 'indeterminate'];
        $id = null;
        foreach ($wanted as $category) {
            foreach ((array) $transitions as $transition) {
                if (($transition['to']['statusCategory']['key'] ?? null) === $category) {
                    $id = (string) $transition['id'];
                    break 2;
                }
            }
        }

        if ($id === null) {
            throw new TrackerException('No Jira transition '.($closed ? 'closes' : 'reopens').' '.$externalId.' in its workflow.');
        }

        $this->send($connection, fn (PendingRequest $http) => $http->post($path, ['transition' => ['id' => $id]]));
    }

    public function verifyWebhook(TrackerConnection $connection, array $headers, string $body): bool
    {
        return Signature::valid($connection->webhook_secret, $body, $headers['x-hub-signature'] ?? null);
    }

    public function parseWebhook(TrackerConnection $connection, array $headers, string $body): ?TrackerWebhook
    {
        $payload = json_decode($body, true);
        if (! is_array($payload) || ($payload['webhookEvent'] ?? null) !== 'jira:issue_updated') {
            return null;
        }

        $key = $payload['issue']['key'] ?? null;
        $category = $payload['issue']['fields']['status']['statusCategory']['key'] ?? null;
        $prefix = strtoupper($this->projectKey($connection)).'-';

        if (! is_string($key) || ! str_starts_with(strtoupper($key), $prefix) || ! is_string($category)) {
            return null;
        }

        return new TrackerWebhook(
            deliveryId: (string) ($headers['x-atlassian-webhook-identifier'] ?? hash('sha256', $body)),
            event: 'jira:issue_updated',
            externalId: $key,
            closed: $category === 'done',
        );
    }

    /**
     * Plain text as an Atlassian Document Format doc: one paragraph per line.
     *
     * @return array<string,mixed>
     */
    public static function document(string $text): array
    {
        $paragraphs = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $paragraphs[] = $line === ''
                ? ['type' => 'paragraph', 'content' => []]
                : ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $line]]];
        }

        return ['type' => 'doc', 'version' => 1, 'content' => $paragraphs];
    }

    private function projectKey(TrackerConnection $connection): string
    {
        $key = $connection->setting('project_key');
        if ($key === '') {
            throw new TrackerException('Set the Jira project key.');
        }

        return $key;
    }

    private function siteUrl(TrackerConnection $connection): string
    {
        $url = rtrim($connection->setting('site_url'), '/');
        if (! preg_match('#^https://[a-z0-9-]+\.atlassian\.net$#i', $url)) {
            throw new TrackerException('The Jira site must look like https://your-team.atlassian.net.');
        }

        return $url;
    }

    /** @param  callable(PendingRequest):Response  $call */
    private function send(TrackerConnection $connection, callable $call): Response
    {
        $email = $connection->credential('email');
        $token = $connection->credential('api_token');
        if ($email === '' || $token === '') {
            throw new TrackerException('Add the Jira account email and API token.');
        }

        $http = Http::baseUrl($this->siteUrl($connection))
            ->withBasicAuth($email, $token)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(15);

        try {
            $response = $call($http);
        } catch (ConnectionException) {
            throw new TrackerException('Could not reach Jira.');
        }

        if ($response->failed()) {
            throw new TrackerException(match ($response->status()) {
                401 => 'Jira rejected the email or API token.',
                403 => 'The Jira account cannot create or transition issues in this project.',
                404 => 'Jira project or issue not found.',
                400 => 'Jira refused the request (check the issue type exists in the project).',
                default => 'Jira returned HTTP '.$response->status().'.',
            });
        }

        return $response;
    }
}
