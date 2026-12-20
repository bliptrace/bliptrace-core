<?php

declare(strict_types=1);

use Bliptrace\Core\Actions\MaintainLogPartitions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Log records: append-only, written by the Go ingest API (POST /v1/logs), read by the
 * app's Logs page. Postgres: range-partitioned monthly on logged_at like occurrences;
 * bliptrace:logs:maintain creates partitions ahead and drops those past
 * bliptrace.logs.retention_days. Shared contract with bliptrace-api: do not diverge
 * without re-pinning it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            // Non-Postgres (the app's sqlite test suite): same columns, no partitioning.
            Schema::create('log_records', function (Blueprint $table): void {
                $table->uuid('uuid');
                $table->unsignedBigInteger('project_id');
                $table->timestampTz('logged_at');
                $table->text('level');
                $table->text('message')->default('');
                $table->text('logger')->default('');
                $table->jsonb('attributes')->default('{}');
                $table->text('trace_id')->default('');
                $table->text('request_id')->default('');
                $table->text('release')->default('');
                $table->text('environment')->default('');
                $table->timestampTz('received_at')->useCurrent();
                $table->primary(['project_id', 'logged_at', 'uuid']);
                $table->index(['project_id', 'level', 'logged_at']);
                $table->index(['project_id', 'trace_id']);
                $table->index(['project_id', 'request_id']);
            });

            return;
        }

        DB::statement(<<<'SQL'
            CREATE TABLE log_records (
                uuid         uuid        NOT NULL DEFAULT gen_random_uuid(),
                project_id   bigint      NOT NULL,
                logged_at    timestamptz NOT NULL,
                level        text        NOT NULL,
                message      text        NOT NULL DEFAULT '',
                logger       text        NOT NULL DEFAULT '',
                attributes   jsonb       NOT NULL DEFAULT '{}',
                trace_id     text        NOT NULL DEFAULT '',
                request_id   text        NOT NULL DEFAULT '',
                release      text        NOT NULL DEFAULT '',
                environment  text        NOT NULL DEFAULT '',
                received_at  timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (project_id, logged_at, uuid)
            ) PARTITION BY RANGE (logged_at)
        SQL);
        DB::statement('CREATE INDEX log_records_project_level_idx ON log_records (project_id, level, logged_at DESC)');
        DB::statement("CREATE INDEX log_records_project_trace_idx ON log_records (project_id, trace_id) WHERE trace_id <> ''");
        DB::statement("CREATE INDEX log_records_project_request_idx ON log_records (project_id, request_id) WHERE request_id <> ''");
        DB::statement('CREATE TABLE log_records_default PARTITION OF log_records DEFAULT');

        app(MaintainLogPartitions::class)->ensurePartitions();
    }

    public function down(): void
    {
        Schema::dropIfExists('log_records'); // drops every partition with it
    }
};
