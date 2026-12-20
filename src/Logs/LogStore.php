<?php

declare(strict_types=1);

namespace Bliptrace\Core\Logs;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Log records in Postgres (`log_records`, range-partitioned monthly on logged_at).
 * Production writes come from the Go ingest API (POST /v1/logs), already scrubbed;
 * core owns the schema and the read queries, and can write for demos and tests.
 *
 * Every read is scoped to one project and a time window, so a query only ever touches
 * the partitions that window covers.
 */
class LogStore
{
    public const TABLE = 'log_records';

    /** Severity names, lowest first (syslog/PSR-3 plus OTel trace). */
    public const LEVELS = ['trace', 'debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];

    /** Attribute keys a filter may name: flat, dotted names such as http.method. */
    public const ATTRIBUTE_KEY = '/^[A-Za-z0-9_.\-]{1,128}$/';

    /**
     * Write one record. The Go API is the production writer; this is for demos and tests,
     * so the caller must pass already-scrubbed values.
     *
     * @param  array{project_id:int, logged_at?:string, level?:string, message?:string, logger?:string, attributes?:array<string,mixed>, trace_id?:string, request_id?:string, release?:string, environment?:string, uuid?:string}  $record
     */
    public function record(array $record): string
    {
        $uuid = $record['uuid'] ?? (string) Str::uuid();

        DB::table(self::TABLE)->insert([
            'uuid' => $uuid,
            'project_id' => $record['project_id'],
            'logged_at' => self::at(CarbonImmutable::parse($record['logged_at'] ?? 'now')),
            'level' => in_array($record['level'] ?? 'info', self::LEVELS, true) ? ($record['level'] ?? 'info') : 'info',
            'message' => $record['message'] ?? '',
            'logger' => $record['logger'] ?? '',
            'attributes' => json_encode((object) ($record['attributes'] ?? []), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'trace_id' => $record['trace_id'] ?? '',
            'request_id' => $record['request_id'] ?? '',
            'release' => $record['release'] ?? '',
            'environment' => $record['environment'] ?? '',
        ]);

        return $uuid;
    }

    /**
     * Newest first within [from, to]. `before` pages backwards: pass the logged_at of the
     * last row shown. Text search is a bounded, case-insensitive substring match.
     *
     * @param  array{levels?:list<string>, search?:string, attribute_key?:string, attribute_value?:string, trace_id?:string, request_id?:string, environment?:string, release?:string}  $filters
     * @return list<LogRecord>
     */
    public function search(int $projectId, CarbonInterface $from, CarbonInterface $to, array $filters = [], int $limit = 100, ?CarbonInterface $before = null): array
    {
        $limit = max(1, min($limit, (int) config('bliptrace.logs.max_page', 500)));
        $query = $this->window($projectId, $from, $to);

        if ($before !== null) {
            $query->where('logged_at', '<', self::at($before));
        }

        $levels = array_values(array_intersect($filters['levels'] ?? [], self::LEVELS));
        if ($levels !== []) {
            $query->whereIn('level', $levels);
        }

        foreach (['trace_id', 'request_id', 'environment', 'release'] as $column) {
            $value = trim((string) ($filters[$column] ?? ''));
            if ($value !== '') {
                $query->where($column, $value);
            }
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $this->whereContains($query, 'message', Str::limit($search, 200, ''));
        }

        $key = trim((string) ($filters['attribute_key'] ?? ''));
        if ($key !== '') {
            if (! preg_match(self::ATTRIBUTE_KEY, $key)) {
                throw new InvalidArgumentException('Attribute keys may only contain letters, digits, dots, dashes and underscores.');
            }
            $value = (string) ($filters['attribute_value'] ?? '');
            $value === ''
                ? $query->whereNotNull('attributes->'.$key)
                : $query->where('attributes->'.$key, $value);
        }

        return $query->orderByDesc('logged_at')->orderByDesc('uuid')->limit($limit)->get()
            ->map(static fn (object $row): LogRecord => LogRecord::fromRow($row))
            ->values()
            ->all();
    }

    /** One record of the project, looked up within the window it was listed in. */
    public function find(int $projectId, string $uuid, CarbonInterface $from, CarbonInterface $to): ?LogRecord
    {
        if (! Str::isUuid($uuid)) {
            return null;
        }

        $row = $this->window($projectId, $from, $to)->where('uuid', $uuid)->first();

        return $row === null ? null : LogRecord::fromRow($row);
    }

    /** @return array<string,int> level => count within the window */
    public function levelCounts(int $projectId, CarbonInterface $from, CarbonInterface $to): array
    {
        return $this->window($projectId, $from, $to)
            ->selectRaw('level, count(*) as n')
            ->groupBy('level')
            ->pluck('n', 'level')
            ->map(static fn ($n): int => (int) $n)
            ->all();
    }

    private function window(int $projectId, CarbonInterface $from, CarbonInterface $to): Builder
    {
        return DB::table(self::TABLE)
            ->where('project_id', $projectId)
            ->where('logged_at', '>=', self::at($from))
            ->where('logged_at', '<=', self::at($to));
    }

    /**
     * One timestamp format for writes and bounds alike, so comparisons hold on a
     * database without a real timestamptz type (the app's sqlite tests) too.
     */
    private static function at(CarbonInterface $time): string
    {
        return CarbonImmutable::instance($time)->utc()->format('Y-m-d\TH:i:s.uP');
    }

    private function whereContains(Builder $query, string $column, string $needle): void
    {
        $pattern = '%'.addcslashes($needle, '\\%_').'%';

        DB::getDriverName() === 'pgsql'
            ? $query->where($column, 'ilike', $pattern)
            : $query->whereRaw("lower({$column}) like lower(?) escape '\\'", [$pattern]);
    }
}
