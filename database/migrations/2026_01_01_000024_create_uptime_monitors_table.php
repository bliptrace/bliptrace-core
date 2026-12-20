<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('uptime_monitors', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('url', 2048);
            $table->string('method', 8)->default('GET');           // GET or HEAD
            $table->unsignedSmallInteger('expected_status')->nullable(); // null = any 2xx/3xx
            $table->unsignedInteger('interval_minutes');
            $table->unsignedTinyInteger('timeout_seconds')->default(10);
            $table->unsignedTinyInteger('failure_threshold')->default(2); // consecutive failures before Down
            $table->string('status')->default('new');              // UptimeStatus
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('next_check_at')->nullable();
            $table->unsignedSmallInteger('last_status_code')->nullable();
            $table->unsignedInteger('last_response_ms')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamp('down_since')->nullable();
            $table->timestamps();

            $table->index(['status', 'next_check_at']);
            $table->index('next_check_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('uptime_monitors');
    }
};
