<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which key sent each event, so one project can be filtered by application (app#160).
 * Null for events stored before this. No foreign key: occurrences is append-only and
 * partitioned, and a deleted key must not touch it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('occurrences', fn (Blueprint $table) => $table->unsignedBigInteger('ingest_key_id')->nullable());
    }

    public function down(): void
    {
        Schema::table('occurrences', fn (Blueprint $table) => $table->dropColumn('ingest_key_id'));
    }
};
