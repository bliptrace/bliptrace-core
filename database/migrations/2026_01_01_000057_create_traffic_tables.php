<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Traffic monitoring totals (ADR-003). One row per series, sender and sending interval,
 * never one per request, so storage follows the number of routes and not the traffic.
 *
 * With TimescaleDB, traffic_points is a hypertable and the hourly and daily totals,
 * compression and retention are its own jobs. Without it (dev, tests) the same names
 * exist as a plain table and plain views, so readers use one set of queries.
 */
return new class extends Migration
{
    /** Response-time buckets b0..b14: 14 upper bounds plus everything above the last. */
    private const BUCKETS = 15;

    /** Continuous aggregates and their policies cannot be created in a transaction. */
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::create('traffic_series', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingest_key_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);   // http | message
            $table->string('route', 200); // template, never the real URL; "other" past the series limit
            $table->string('method', 16)->default('');
            $table->string('status', 8);  // 2xx..5xx | ok | error
            $table->string('environment', 64)->default('');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['ingest_key_id', 'kind', 'route', 'method', 'status', 'environment'], 'traffic_series_identity');
            $table->index('project_id');
        });

        Schema::create('traffic_points', function (Blueprint $table): void {
            $table->timestampTz('at', 6);
            $table->unsignedBigInteger('series_id');
            $table->bigInteger('instance'); // hash of the sender's instance id
            $table->unsignedBigInteger('count');
            $table->double('sum_ms');
            foreach (range(0, self::BUCKETS - 1) as $i) {
                $table->unsignedBigInteger("b{$i}")->default(0);
            }
            // A resent batch carries the same times, so it is a no-op here.
            $table->primary(['series_id', 'at', 'instance']);
        });

        if ($this->timescale()) {
            $this->timescaleUp();

            return;
        }

        foreach (['hour' => 'traffic_hours', 'day' => 'traffic_days'] as $unit => $view) {
            DB::statement("CREATE VIEW {$view} AS SELECT {$this->trunc($unit)} AS bucket, series_id, {$this->sums()} FROM traffic_points GROUP BY 1, 2");
        }
    }

    public function down(): void
    {
        $kind = $this->timescale() ? 'MATERIALIZED VIEW' : 'VIEW';
        DB::statement("DROP {$kind} IF EXISTS traffic_days");
        DB::statement("DROP {$kind} IF EXISTS traffic_hours");
        Schema::dropIfExists('traffic_points');
        Schema::dropIfExists('traffic_series');
    }

    private function timescaleUp(): void
    {
        DB::statement("SELECT create_hypertable('traffic_points', 'at', chunk_time_interval => interval '1 day', create_default_indexes => false)");

        DB::statement("CREATE MATERIALIZED VIEW traffic_hours WITH (timescaledb.continuous, timescaledb.materialized_only = false) AS
            SELECT time_bucket('1 hour', at) AS bucket, series_id, {$this->sums()} FROM traffic_points GROUP BY 1, 2 WITH NO DATA");
        DB::statement("CREATE MATERIALIZED VIEW traffic_days WITH (timescaledb.continuous, timescaledb.materialized_only = false) AS
            SELECT time_bucket('1 day', bucket) AS bucket, series_id, {$this->sums()} FROM traffic_hours GROUP BY 1, 2 WITH NO DATA");

        // Each refresh window ends well inside the retention of what it reads, so a
        // refresh never recomputes a total from rows that are already gone.
        DB::statement("SELECT add_continuous_aggregate_policy('traffic_hours', start_offset => interval '3 days', end_offset => interval '1 hour', schedule_interval => interval '15 minutes')");
        DB::statement("SELECT add_continuous_aggregate_policy('traffic_days', start_offset => interval '7 days', end_offset => interval '1 day', schedule_interval => interval '6 hours')");

        DB::statement("ALTER TABLE traffic_points SET (timescaledb.compress, timescaledb.compress_segmentby = 'series_id', timescaledb.compress_orderby = 'at DESC, instance')");
        DB::statement("SELECT add_compression_policy('traffic_points', interval '2 days')");

        DB::statement("SELECT add_retention_policy('traffic_points', interval '7 days')");
        DB::statement("SELECT add_retention_policy('traffic_hours', interval '90 days')");
        DB::statement("SELECT add_retention_policy('traffic_days', interval '365 days')");
    }

    private function sums(): string
    {
        $columns = ['count', 'sum_ms', ...array_map(fn (int $i): string => "b{$i}", range(0, self::BUCKETS - 1))];

        return implode(', ', array_map(fn (string $c): string => "sum({$c}) AS {$c}", $columns));
    }

    private function trunc(string $unit): string
    {
        return DB::getDriverName() === 'pgsql'
            ? "date_trunc('{$unit}', at, 'UTC')"
            : ($unit === 'hour' ? "strftime('%Y-%m-%d %H:00:00', at)" : "strftime('%Y-%m-%d 00:00:00', at)");
    }

    private function timescale(): bool
    {
        return DB::getDriverName() === 'pgsql'
            && DB::table('pg_extension')->where('extname', 'timescaledb')->exists();
    }
};
