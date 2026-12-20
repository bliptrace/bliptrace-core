<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Inbound tracker webhook ledger: one row per delivery, so a redelivery is a no-op. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tracker_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tracker_connection_id')->constrained()->cascadeOnDelete();
            $table->string('delivery_id');
            $table->string('event');
            $table->string('outcome');
            $table->timestamp('received_at');

            $table->unique(['tracker_connection_id', 'delivery_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tracker_events');
    }
};
