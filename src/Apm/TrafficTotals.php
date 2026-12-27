<?php

declare(strict_types=1);

namespace Bliptrace\Core\Apm;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Reads traffic totals (ADR-003) for the applications (ingest keys) a page shows.
 * It only ever reads totals: there are no individual requests to load.
 *
 * Percentiles are estimates, interpolated inside fixed response-time buckets.
 */
class TrafficTotals
{
    /** Upper bounds in ms of b0..b13; b14 is everything slower. OpenTelemetry's advised bounds. */
    public const BOUNDS = [5, 10, 25, 50, 75, 100, 250, 500, 750, 1000, 2500, 5000, 7500, 10000];

    /** Range => [source, its time column, hours covered, seconds per chart step]. */
    public const RANGES = [
        '1h' => ['traffic_points', 'at', 1, 60],
        '24h' => ['traffic_points', 'at', 24, 900],
        '7d' => ['traffic_hours', 'bucket', 168, 3600 * 3],
        '30d' => ['traffic_hours', 'bucket', 720, 3600 * 12],
        '1y' => ['traffic_days', 'bucket', 8760, 86400 * 7],
    ];

    /**
     * @param  list<int>  $keyIds
     * @return array{count:int,errors:int,error_rate:float,avg:float,p50:float,p95:float,p99:float}
     */
    public function summary(array $keyIds, string $range): array
    {
        $row = (array) $this->query($keyIds, $range)->selectRaw($this->sums())->first();

        return $this->figures($row);
    }

    /**
     * Busiest routes first.
     *
     * @param  list<int>  $keyIds
     * @return list<array{kind:string,method:string,route:string,count:int,errors:int,error_rate:float,avg:float,p50:float,p95:float,p99:float}>
     */
    public function routes(array $keyIds, string $range, int $limit = 50): array
    {
        return $this->query($keyIds, $range)
            ->selectRaw('s.kind, s.method, s.route, '.$this->sums())
            ->groupBy('s.kind', 's.method', 's.route')
            ->orderByRaw('SUM(t.count) DESC')
            ->limit($limit)
            ->get()
            ->map(fn (object $r): array => [
                'kind' => (string) $r->kind, 'method' => (string) $r->method, 'route' => (string) $r->route,
                ...$this->figures((array) $r),
            ])
            ->values()->all();
    }

    /**
     * One point per chart step, empty steps included, oldest first.
     *
     * @param  list<int>  $keyIds
     * @return list<array{at:CarbonImmutable,count:int,errors:int,p95:float}>
     */
    public function timeline(array $keyIds, string $range): array
    {
        [, $column, $hours, $step] = self::RANGES[$range];
        $epoch = DB::getDriverName() === 'pgsql'
            ? "FLOOR(EXTRACT(EPOCH FROM t.{$column}) / {$step})"
            : "CAST(strftime('%s', t.{$column}) AS INTEGER) / {$step}";

        $rows = $this->query($keyIds, $range)
            ->selectRaw("{$epoch} AS step, ".$this->sums())
            ->groupByRaw('1')
            ->get()
            ->keyBy(fn (object $r): int => (int) $r->step);

        $last = intdiv(CarbonImmutable::now()->getTimestamp(), $step);
        $out = [];
        for ($i = $last - intdiv($hours * 3600, $step) + 1; $i <= $last; $i++) {
            $f = $this->figures((array) ($rows[$i] ?? []));
            $out[] = ['at' => CarbonImmutable::createFromTimestampUTC($i * $step), 'count' => $f['count'], 'errors' => $f['errors'], 'p95' => $f['p95']];
        }

        return $out;
    }

    /** @param  list<int>  $keyIds */
    public function lastSeen(array $keyIds): ?CarbonImmutable
    {
        $at = $this->query($keyIds, '24h')->max('t.at');

        return $at === null ? null : CarbonImmutable::parse((string) $at)->utc();
    }

    /** @param  list<int>  $keyIds */
    private function query(array $keyIds, string $range): Builder
    {
        [$table, $column, $hours] = self::RANGES[$range];

        return DB::table("{$table} as t")
            ->join('traffic_series as s', 's.id', '=', 't.series_id')
            ->whereIn('s.ingest_key_id', $keyIds)
            ->where("t.{$column}", '>=', CarbonImmutable::now('UTC')->subHours($hours)->toDateTimeString());
    }

    private function sums(): string
    {
        $sums = ['SUM(t.count) AS count', 'SUM(t.sum_ms) AS sum_ms', "SUM(CASE WHEN s.status IN ('5xx', 'error') THEN t.count ELSE 0 END) AS errors"];
        foreach (range(0, count(self::BOUNDS)) as $i) {
            $sums[] = "SUM(t.b{$i}) AS b{$i}";
        }

        return implode(', ', $sums);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{count:int,errors:int,error_rate:float,avg:float,p50:float,p95:float,p99:float}
     */
    private function figures(array $row): array
    {
        $count = (int) ($row['count'] ?? 0);
        $errors = (int) ($row['errors'] ?? 0);
        $buckets = array_map(fn (int $i): int => (int) ($row["b{$i}"] ?? 0), range(0, count(self::BOUNDS)));

        return [
            'count' => $count,
            'errors' => $errors,
            'error_rate' => $count > 0 ? $errors / $count : 0.0,
            'avg' => $count > 0 ? (float) $row['sum_ms'] / $count : 0.0,
            'p50' => self::percentile($buckets, 0.50),
            'p95' => self::percentile($buckets, 0.95),
            'p99' => self::percentile($buckets, 0.99),
        ];
    }

    /** @param  list<int>  $buckets */
    public static function percentile(array $buckets, float $q): float
    {
        $rank = $q * array_sum($buckets);
        if ($rank <= 0) {
            return 0.0;
        }

        $seen = 0;
        foreach ($buckets as $i => $n) {
            if ($n > 0 && $seen + $n >= $rank) {
                $low = $i === 0 ? 0 : self::BOUNDS[$i - 1];
                $high = self::BOUNDS[$i] ?? $low; // slower than the last bound: report that bound

                return $low + ($high - $low) * (($rank - $seen) / $n);
            }
            $seen += $n;
        }

        return (float) self::BOUNDS[count(self::BOUNDS) - 1];
    }
}
