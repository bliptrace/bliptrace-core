<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per monitor per UTC day: how many checks (or pings) ran and how many
 * failed. Status pages draw their 90-day bars from it without storing every check.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('monitor_daily_stats', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('uptime_monitor_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('heartbeat_monitor_id')->nullable()->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('checks')->default(0);
            $table->unsignedInteger('failures')->default(0);
            $table->timestamps();

            $table->unique(['uptime_monitor_id', 'day']);
            $table->unique(['heartbeat_monitor_id', 'day']);
            $table->index('day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('monitor_daily_stats');
    }
};
