<?php

declare(strict_types=1);

namespace Bliptrace\Core\Metrics;

use Bliptrace\Core\Contracts\MetricStore;
use Bliptrace\Core\Models\MetricPoint;

/**
 * Eloquent/Postgres MetricStore driver (spec §8, §18) — the production driver
 * (Postgres; rows fed by the Go ingest API). Daily aggregation is grouped in SQL via
 * date() so it works on SQLite (tests) + Postgres.
 */
class EloquentMetricStore implements MetricStore
{
    public function record(array $point): void
    {
        MetricPoint::create([
            'project_id' => $point['project_id'],
            'name' => $point['name'] ?? 'unknown',
            'value' => (float) ($point['value'] ?? 0),
            'recorded_at' => $point['recorded_at'] ?? now(),
        ]);
    }

    public function names(array $projectIds, int $sinceHours = 168): array
    {
        return MetricPoint::whereIn('project_id', $projectIds)
            ->where('recorded_at', '>=', now()->subHours($sinceHours))
            ->distinct()
            ->orderBy('name')
            ->pluck('name')
            ->all();
    }

    public function series(array $projectIds, string $name, int $sinceHours = 168): array
    {
        return MetricPoint::whereIn('project_id', $projectIds)
            ->where('name', $name)
            ->where('recorded_at', '>=', now()->subHours($sinceHours))
            ->selectRaw('date(recorded_at) as day, sum(value) as total, count(*) as points')
            ->groupBy('day')
            ->orderBy('day')
            ->toBase() // aggregate rows (day/total/points), not MetricPoint models
            ->get()
            ->map(fn ($r) => [
                'day' => (string) $r->day,
                'sum' => (float) $r->total,
                'count' => (int) $r->points,
                'avg' => $r->points > 0 ? round((float) $r->total / (int) $r->points, 3) : 0.0,
            ])
            ->all();
    }
}
