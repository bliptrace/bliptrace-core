<?php

declare(strict_types=1);

namespace Bliptrace\Core\Analytics;

use Bliptrace\Core\Models\Deploy;
use Bliptrace\Core\Models\Issue;
use Bliptrace\Core\Stores\PostgresOccurrenceStore;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Release health from errors (spec §8, P3). SDKs send errors, not sessions, so a
 * crash-free session/user rate cannot be computed yet: `crash_free_rate` is always
 * null and `sessions_available` false, and the UI says so. What is reported is
 * error-based: error events, errors per hour since the release was first seen,
 * affected users, new issues (first seen in this release), and adoption as this
 * release's share of its environment's errors in the last 24 hours.
 */
class ReleaseHealth
{
    public function __construct(private readonly PostgresOccurrenceStore $occurrences) {}

    /** @return array<string,mixed> */
    public function compare(int $projectId, string $before, string $after): array
    {
        $beforeFingerprints = Issue::where('project_id', $projectId)
            ->where('release', $before)->pluck('fingerprint')->all();

        $newIssues = Issue::where('project_id', $projectId)
            ->where('release', $after)
            ->whereNotIn('fingerprint', $beforeFingerprints ?: ['__none__'])
            ->count();

        $beforeOcc = $this->occurrences->countForRelease($projectId, $before);
        $afterOcc = $this->occurrences->countForRelease($projectId, $after);

        return [
            'before' => ['release' => $before, 'occurrences' => $beforeOcc],
            'after' => ['release' => $after, 'occurrences' => $afterOcc],
            'new_issues' => $newIssues,
            'occurrence_delta' => $afterOcc - $beforeOcc,
            'regressed' => $afterOcc > $beforeOcc || $newIssues > 0,
        ];
    }

    /**
     * Health of each release seen in the last `$days` days, newest activity first.
     *
     * @return list<array{release:string,environment:string,events:int,issues:int,new_issues:int,users:int,errors_per_hour:float,adoption_24h:float|null,first_seen:CarbonImmutable,last_seen:CarbonImmutable,deployed_at:CarbonImmutable|null,crash_free_rate:null,sessions_available:false}>
     */
    public function releases(int $projectId, ?string $environment = null, int $days = 30, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $since = $now->subDays(max(1, min(90, $days)));

        $rows = $this->occurrences->releaseStats($projectId, $since, $environment);
        if ($rows === []) {
            return [];
        }

        $recent = $this->occurrences->releaseStats($projectId, $now->subDay(), $environment);
        $recentByEnv = [];
        $recentByRelease = [];
        foreach ($recent as $row) {
            $recentByEnv[$row['environment']] = ($recentByEnv[$row['environment']] ?? 0) + $row['events'];
            $recentByRelease[$row['release']."\0".$row['environment']] = $row['events'];
        }

        $releases = array_values(array_unique(array_column($rows, 'release')));

        $newIssues = Issue::query()
            ->where('project_id', $projectId)
            ->whereIn('release', $releases)
            ->when($environment !== null, fn ($q) => $q->where('environment', $environment))
            ->groupBy('release', 'environment')
            ->selectRaw('release, environment, count(*) AS total')
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($r) => [$r->release."\0".($r->environment ?? '') => (int) $r->total])
            ->all();

        $deploys = Deploy::query()
            ->where('project_id', $projectId)
            ->whereIn('release', $releases)
            ->orderBy('deployed_at')
            ->get(['release', 'environment', 'deployed_at']);

        $out = [];
        foreach ($rows as $row) {
            $key = $row['release']."\0".$row['environment'];
            $first = CarbonImmutable::parse($row['first_seen']);
            $last = CarbonImmutable::parse($row['last_seen']);

            $deploy = $deploys->first(fn (Deploy $d) => $d->release === $row['release']
                && in_array($d->environment, [$row['environment'], null, ''], true));
            $deployedAt = $deploy?->deployed_at ? CarbonImmutable::instance($deploy->deployed_at) : null;

            $start = $deployedAt !== null && $deployedAt->lessThan($first) ? $deployedAt : $first;
            $hours = max(1.0, (float) $start->diffInMinutes($now, true) / 60);

            $envRecent = $recentByEnv[$row['environment']] ?? 0;

            $out[] = [
                'release' => $row['release'],
                'environment' => $row['environment'],
                'events' => $row['events'],
                'issues' => $row['issues'],
                'new_issues' => $newIssues[$key] ?? 0,
                'users' => $row['users'],
                'errors_per_hour' => round((float) $row['events'] / $hours, 2),
                'adoption_24h' => $envRecent > 0 ? round(100 * (float) ($recentByRelease[$key] ?? 0) / $envRecent, 1) : null,
                'first_seen' => $first,
                'last_seen' => $last,
                'deployed_at' => $deployedAt,
                'crash_free_rate' => null,
                'sessions_available' => false,
            ];
        }

        return $out;
    }

    /**
     * The health row for one release, merged across environments when none is given.
     *
     * @return array{release:string,events:int,issues:int,new_issues:int,users:int,errors_per_hour:float}|null
     */
    public function forRelease(int $projectId, string $release, ?string $environment = null, int $days = 30): ?array
    {
        $rows = array_values(array_filter(
            $this->releases($projectId, $environment, $days),
            fn (array $r) => $r['release'] === $release,
        ));

        if ($rows === []) {
            return null;
        }

        return [
            'release' => $release,
            'events' => array_sum(array_column($rows, 'events')),
            'issues' => array_sum(array_column($rows, 'issues')),
            'new_issues' => array_sum(array_column($rows, 'new_issues')),
            'users' => array_sum(array_column($rows, 'users')),
            'errors_per_hour' => round(array_sum(array_column($rows, 'errors_per_hour')), 2),
        ];
    }
}
