<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The effective quota of each account, computed by core (SyncAccountQuota) from the
 * plan defaults in config plus the entitlement override, and read by the Go ingest API
 * with the ingest key. Keeping the computed value in a row means the API never has to
 * know the plan rules: core is the single source of truth.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_quotas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enforced')->default(false);                  // the config switch at sync time
            $table->unsignedBigInteger('monthly_event_limit')->nullable(); // null => unlimited
            $table->unsignedInteger('spike_per_minute')->nullable();        // null => no spike cap
            $table->date('warned_period')->nullable();                      // month of the last warning
            $table->unsignedSmallInteger('warned_percent')->nullable();     // highest threshold warned that month
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_quotas');
    }
};
