<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A row on a status page, backed by exactly one uptime or heartbeat monitor. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('status_page_components', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('status_page_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->foreignId('uptime_monitor_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('heartbeat_monitor_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['status_page_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('status_page_components');
    }
};
