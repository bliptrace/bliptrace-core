<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-account and per-project overrides of the fair-use event quota. NULL means
 * "use the plan default from config('bliptrace.quotas')".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entitlements', function (Blueprint $table): void {
            $table->unsignedBigInteger('monthly_event_limit')->nullable(); // null => plan default
        });

        Schema::table('projects', function (Blueprint $table): void {
            $table->unsignedInteger('spike_limit_per_minute')->nullable(); // null => account default
        });
    }

    public function down(): void
    {
        Schema::table('entitlements', function (Blueprint $table): void {
            $table->dropColumn('monthly_event_limit');
        });

        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn('spike_limit_per_minute');
        });
    }
};
