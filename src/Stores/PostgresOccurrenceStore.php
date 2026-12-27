<?php

declare(strict_types=1);

namespace Bliptrace\Core\Stores;

use Bliptrace\Core\Contracts\OccurrenceCounter;
use Bliptrace\Core\Contracts\OccurrenceStore;
use Bliptrace\Core\Contracts\OccurrenceWriter;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Occurrences in Postgres (`occurrences`, range-partitioned monthly on occurred_at).
 * Production writes come from the Go api; core owns the schema + read queries and
 * can write for the app/tests.
 *
 * Idempotency is per (project_id, event_id, occurred_at), NOT event_id alone: the PK
 * must include the partition key (occurred_at), so a retry that re-sends the same
 * event_id with a different occurred_at lands as a second row. Clients must replay
 * the original occurred_at.
 */
class PostgresOccurrenceStore implements OccurrenceCounter, OccurrenceStore, OccurrenceWriter
{
    private const TABLE = 'occurrences';

    public function record(array $occurrence): void
    {
        $payload = $occurrence['payload'] ?? [];

        $this->table()->insertOrIgnore([
            'event_id' => (string) ($occurrence['event_id'] ?? '') ?: (string) Str::uuid(),
            'project_id' => (int) ($occurrence['project_id'] ?? 0),
            'ingest_key_id' => $occurrence['ingest_key_id'] ?? null,
            'issue_uuid' => (string) ($occurrence['issue_uuid'] ?? ''),
            'fingerprint' => (string) ($occurrence['fingerprint'] ?? ''),
            'level' => (string) ($occurrence['level'] ?? 'error'),
            'environment' => (string) ($occurrence['environment'] ?? ''),
            'release' => (string) ($occurrence['release'] ?? ''),
            'message' => (string) ($occurrence['message'] ?? ''),
            'occurred_at' => $occurrence['occurred_at'] ?? gmdate('Y-m-d H:i:s.v\Z'),
            'payload' => is_string($payload) ? $payload : json_encode($payload, JSON_UNESCAPED_SLASHES),
        ]);
    }

    public function forIssue(string $issueUuid, int $limit = 50): iterable
    {
        return $this->issueQuery($issueUuid)
            ->orderByDesc('occurred_at')
            ->limit($limit)
            ->get()
            ->map(static fn ($r) => (array) $r)
            ->all();
    }

    public function sparkline(string $issueUuid, string $interval = '1h'): array
    {
        return $this->buckets($this->issueQuery($issueUuid), $interval);
    }

    /**
     * Events over time across one or more projects (for analytics), last $hours hours.
     *
     * @param  array<int,int>  $projectIds
     * @return array<int,array{bucket:string,count:int}>
     */
    public function eventsOverTime(array $projectIds, string $interval = '1h', int $hours = 48): array
    {
        if ($projectIds === []) {
            return [];
        }

        return $this->buckets(
            $this->table()
                ->whereIn('project_id', array_map('intval', $projectIds))
                ->where('occurred_at', '>=', now()->subHours($hours)),
            $interval,
        );
    }

    public function countSince(string $issueUuid, DateTimeInterface $since): int
    {
        return $this->issueQuery($issueUuid)->where('occurred_at', '>=', $since)->count();
    }

    /** Total occurrences for a project release — used by ReleaseHealth. */
    public function countForRelease(int $projectId, string $release): int
    {
        return $this->table()->where('project_id', $projectId)->where('release', $release)->count();
    }

    /**
     * Occurrence counts per project since a point in time (Integration API stats).
     *
     * @param  array<int,int>  $projectIds
     * @return array<int,int> project_id => count (projects without events are absent)
     */
    public function countsSince(array $projectIds, DateTimeInterface $since): array
    {
        if ($projectIds === []) {
            return [];
        }

        return $this->table()
            ->whereIn('project_id', array_map('intval', $projectIds))
            ->where('occurred_at', '>=', $since)
            ->groupBy('project_id')
            ->selectRaw('project_id, count(*) AS count')
            ->pluck('count', 'project_id')
            ->map(static fn ($count): int => (int) $count)
            ->all();
    }

    /**
     * Error volume per release and environment since a point in time, for release
     * health. Bounded by (project_id, occurred_at), the leading primary-key columns,
     * so Postgres prunes to the partitions in range instead of scanning them all.
     * Affected users counts distinct `context.user.id` values (absent ids are not counted).
     *
     * @return list<array{release:string,environment:string,events:int,issues:int,users:int,first_seen:string,last_seen:string}>
     */
    public function releaseStats(int $projectId, DateTimeInterface $since, ?string $environment = null): array
    {
        $userId = DB::getDriverName() === 'pgsql'
            ? "payload->'context'->'user'->>'id'"
            : "json_extract(payload, '$.context.user.id')";

        return $this->table()
            ->where('project_id', $projectId)
            ->where('occurred_at', '>=', $since)
            ->where('release', '<>', '')
            ->when($environment !== null, fn (Builder $q) => $q->where('environment', $environment))
            ->groupBy('release', 'environment')
            ->selectRaw("release, environment, count(*) AS events, count(DISTINCT issue_uuid) AS issues, count(DISTINCT {$userId}) AS users, min(occurred_at) AS first_seen, max(occurred_at) AS last_seen")
            ->orderByDesc('last_seen')
            ->limit(200)
            ->get()
            ->map(static fn ($row): array => [
                'release' => (string) $row->release,
                'environment' => (string) $row->environment,
                'events' => (int) $row->events,
                'issues' => (int) $row->issues,
                'users' => (int) $row->users,
                'first_seen' => (string) $row->first_seen,
                'last_seen' => (string) $row->last_seen,
            ])
            ->values()
            ->all();
    }

    private function table(): Builder
    {
        return DB::table(self::TABLE);
    }

    /** Scope by project too, so the (project_id, issue_uuid, occurred_at) index is used. */
    private function issueQuery(string $issueUuid): Builder
    {
        return $this->table()
            ->where('project_id', fn (Builder $q) => $q->select('project_id')->from('issues')->where('uuid', $issueUuid))
            ->where('issue_uuid', $issueUuid);
    }

    /** @return array<int,array{bucket:string,count:int}> */
    private function buckets(Builder $query, string $interval): array
    {
        $bucket = DB::getDriverName() === 'pgsql'
            ? "to_char(date_trunc('".match ($interval) {
                '1m' => 'minute', '1d' => 'day', default => 'hour',
            }."', occurred_at AT TIME ZONE 'UTC'), 'YYYY-MM-DD HH24:MI:SS')"
            : "strftime('".match ($interval) {
                '1m' => '%Y-%m-%d %H:%M:00', '1d' => '%Y-%m-%d 00:00:00', default => '%Y-%m-%d %H:00:00',
            }."', occurred_at)";

        return $query->selectRaw($bucket.' AS bucket, count(*) AS count')
            ->groupBy('bucket')->orderBy('bucket')->get()
            ->map(static fn ($r) => ['bucket' => (string) $r->bucket, 'count' => (int) $r->count])
            ->all();
    }
}
