<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Monthly event counters per project, upserted by the Go ingest API every few seconds
 * (never per event): accepted occurrences count towards the quota; the dropped columns
 * record what was shed and why.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_usage', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->date('period');                                   // first day of the month (UTC)
            $table->unsignedBigInteger('accepted')->default(0);       // counts towards the quota
            $table->unsignedBigInteger('dropped_quota')->default(0);  // over the monthly limit
            $table->unsignedBigInteger('dropped_spike')->default(0);  // over the per-minute spike cap
            $table->unsignedBigInteger('ignored')->default(0);        // matched an ignore grouping rule
            $table->timestamp('updated_at')->nullable();

            $table->unique(['project_id', 'period']);
            $table->index('period');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_usage');
    }
};
