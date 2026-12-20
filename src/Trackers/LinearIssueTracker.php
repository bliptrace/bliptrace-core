<?php

declare(strict_types=1);

namespace Bliptrace\Core\Trackers;

use Bliptrace\Core\Contracts\IssueTrackerProvider;
use Bliptrace\Core\Models\TrackerConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Linear through its GraphQL API with a personal API key (sent as the raw
 * Authorization header, which is how Linear takes personal keys).
 * Settings: team_key (e.g. ENG). Tickets are stored by their identifier (ENG-123).
 * Close moves the issue to the team's first "completed" workflow state; reopen to
 * its first "unstarted" state (else "backlog"), so custom workflows work.
 * Inbound: a Linear webhook for Issue events, signed with a hex HMAC-SHA256 of the
 * raw body in the Linear-Signature header.
 */
class LinearIssueTracker implements IssueTrackerProvider
{
    /** Deliveries older than this (by their webhookTimestamp) are refused as replays. */
    public const MAX_WEBHOOK_AGE_SECONDS = 300;

    private const CLOSED_TYPES = ['completed', 'canceled'];

    public function __construct(private readonly string $apiUrl = 'https://api.linear.app/graphql') {}

    public function test(TrackerConnection $connection): void
    {
        $this->teamId($connection);
    }

    public function createTicket(TrackerConnection $connection, string $title, string $body): TrackerTicket
    {
        $data = $this->query($connection, <<<'GQL'
            mutation($input: IssueCreateInput!) {
              issueCreate(input: $input) { success issue { identifier url } }
            }
            GQL, ['input' => [
            'teamId' => $this->teamId($connection),
            'title' => mb_substr($title, 0, 250),
            'description' => $body,
        ]]);

        $identifier = $data['issueCreate']['issue']['identifier'] ?? null;
        $url = $data['issueCreate']['issue']['url'] ?? null;
        if (($data['issueCreate']['success'] ?? false) !== true || ! is_string($identifier) || ! is_string($url)) {
            throw new TrackerException('Linear did not create the issue.');
        }

        return new TrackerTicket($identifier, $url);
    }

    public function setClosed(TrackerConnection $connection, string $externalId, bool $closed): void
    {
        $data = $this->query($connection, <<<'GQL'
            query($id: String!) {
              team(id: $id) { states { nodes { id type position } } }
            }
            GQL, ['id' => $this->teamId($connection)]);

        $states = (array) ($data['team']['states']['nodes'] ?? []);
        usort($states, fn (array $a, array $b): int => ($a['position'] ?? 0) <=> ($b['position'] ?? 0));

        $stateId = null;
        foreach ($closed ? ['completed'] : ['unstarted', 'backlog'] as $type) {
            foreach ($states as $state) {
                if (($state['type'] ?? null) === $type && is_string($state['id'] ?? null)) {
                    $stateId = $state['id'];
                    break 2;
                }
            }
        }

        if ($stateId === null) {
            throw new TrackerException('No Linear workflow state '.($closed ? 'closes' : 'reopens').' '.$externalId.'.');
        }

        $result = $this->query($connection, <<<'GQL'
            mutation($id: String!, $input: IssueUpdateInput!) {
              issueUpdate(id: $id, input: $input) { success }
            }
            GQL, ['id' => $externalId, 'input' => ['stateId' => $stateId]]);

        if (($result['issueUpdate']['success'] ?? false) !== true) {
            throw new TrackerException('Linear did not update '.$externalId.'.');
        }
    }

    public function verifyWebhook(TrackerConnection $connection, array $headers, string $body): bool
    {
        $secret = $connection->webhook_secret;
        $given = trim((string) ($headers['linear-signature'] ?? ''));
        if ($secret === '' || $given === '' || ! hash_equals(hash_hmac('sha256', $body, $secret), strtolower($given))) {
            return false;
        }

        $sentAt = json_decode($body, true)['webhookTimestamp'] ?? null;

        return is_int($sentAt) && abs(now()->getTimestampMs() - $sentAt) <= self::MAX_WEBHOOK_AGE_SECONDS * 1000;
    }

    public function parseWebhook(TrackerConnection $connection, array $headers, string $body): ?TrackerWebhook
    {
        $payload = json_decode($body, true);
        if (! is_array($payload) || ($payload['type'] ?? null) !== 'Issue' || ($payload['action'] ?? null) !== 'update') {
            return null;
        }

        // Only a change of workflow state is an open/close change.
        if (! array_key_exists('stateId', (array) ($payload['updatedFrom'] ?? []))) {
            return null;
        }

        $data = (array) ($payload['data'] ?? []);
        $stateType = $data['state']['type'] ?? null;
        $identifier = $data['identifier'] ?? null;
        if (! is_string($identifier) && is_string($data['team']['key'] ?? null) && is_int($data['number'] ?? null)) {
            $identifier = $data['team']['key'].'-'.$data['number'];
        }

        $prefix = $this->teamKey($connection).'-';
        if (! is_string($identifier) || ! str_starts_with(strtoupper($identifier), $prefix) || ! is_string($stateType)) {
            return null;
        }

        return new TrackerWebhook(
            deliveryId: (string) ($headers['linear-delivery'] ?? hash('sha256', $body)),
            event: 'Issue.update',
            externalId: strtoupper($identifier),
            closed: in_array($stateType, self::CLOSED_TYPES, true),
        );
    }

    private function teamKey(TrackerConnection $connection): string
    {
        $key = strtoupper($connection->setting('team_key'));
        if ($key === '') {
            throw new TrackerException('Set the Linear team key.');
        }

        return $key;
    }

    private function teamId(TrackerConnection $connection): string
    {
        $key = $this->teamKey($connection);
        $data = $this->query($connection, <<<'GQL'
            query($key: String!) {
              teams(filter: { key: { eq: $key } }) { nodes { id } }
            }
            GQL, ['key' => $key]);

        $id = $data['teams']['nodes'][0]['id'] ?? null;
        if (! is_string($id) || $id === '') {
            throw new TrackerException("Linear team {$key} not found, or the API key cannot see it.");
        }

        return $id;
    }

    /**
     * @param  array<string,mixed>  $variables
     * @return array<string,mixed>
     */
    private function query(TrackerConnection $connection, string $query, array $variables): array
    {
        $key = $connection->credential('api_key');
        if ($key === '') {
            throw new TrackerException('Add the Linear API key.');
        }

        try {
            $response = Http::withHeaders(['Authorization' => $key])
                ->acceptJson()
                ->asJson()
                ->connectTimeout(5)
                ->timeout(15)
                ->post($this->apiUrl, ['query' => $query, 'variables' => $variables]);
        } catch (ConnectionException) {
            throw new TrackerException('Could not reach Linear.');
        }

        $this->guard($response);

        return (array) $response->json('data');
    }

    private function guard(Response $response): void
    {
        $code = $response->json('errors.0.extensions.code');
        if ($response->status() === 401 || in_array($code, ['AUTHENTICATION_ERROR', 'UNAUTHENTICATED'], true)) {
            throw new TrackerException('Linear rejected the API key.');
        }
        if ($code === 'FORBIDDEN') {
            throw new TrackerException('The Linear API key cannot create or update issues in this team.');
        }
        if ($response->failed() || $response->json('errors') !== null) {
            throw new TrackerException('Linear refused the request (HTTP '.$response->status().').');
        }
    }
}
