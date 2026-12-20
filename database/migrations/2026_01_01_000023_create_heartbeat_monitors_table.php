<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('heartbeat_monitors', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('token', 64)->unique();       // secret in the public ping URL
            $table->unsignedInteger('interval_minutes');  // expected time between pings
            $table->unsignedInteger('grace_minutes')->default(5);
            $table->string('status')->default('new');     // HeartbeatStatus
            $table->timestamp('last_ping_at')->nullable();
            $table->timestamp('next_due_at')->nullable();  // last ping + interval
            $table->timestamp('down_since')->nullable();
            $table->timestamps();

            $table->index(['status', 'next_due_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('heartbeat_monitors');
    }
};
