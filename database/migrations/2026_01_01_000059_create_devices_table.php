<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Device monitoring (ADR-004): the latest state of each device. bliptrace-api writes the
 * check-in columns; only CheckDevices changes status.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('external_id', 64);          // the id the device sends
            $table->string('name', 120)->default('');
            $table->string('group', 80)->default('');
            $table->string('via', 64)->default('');     // external_id of the gateway reporting for it
            $table->string('firmware', 64)->default('');

            // Two signals: the customer's app, and anything independent of it (binary, monitor).
            // due_at is the time after which the signal counts as silent.
            $table->timestamp('app_seen_at')->nullable();
            $table->timestamp('app_due_at')->nullable();
            $table->timestamp('device_seen_at')->nullable();
            $table->timestamp('device_due_at')->nullable();
            $table->timestamp('offline_at')->nullable(); // a gateway said it disconnected

            $table->string('status', 16)->default('online'); // DeviceStatus
            $table->timestamp('status_since')->useCurrent();

            $table->float('battery_pct')->nullable();
            $table->float('signal_dbm')->nullable();
            $table->float('temp_c')->nullable();
            $table->float('mem_free_pct')->nullable();
            $table->float('disk_free_pct')->nullable();
            $table->unsignedBigInteger('uptime_s')->nullable();
            $table->string('restart_reason', 32)->default('');
            $table->timestamps();

            $table->unique(['project_id', 'external_id']);
            $table->index('app_due_at');
            $table->index('device_due_at');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('devices');
    }
};
