<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Traffic monitoring add-on (ADR-003): one row per purchase or admin grant for one
 * application (ingest key). A key is monitored while it has a row with no ended_at.
 * Not unique per key: a double purchase must stay visible so it can be refunded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('traffic_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingest_key_id')->nullable()->constrained()->nullOnDelete();
            $table->string('interval')->nullable(); // month | year; null = admin grant
            $table->string('stripe_subscription_id')->nullable()->unique(); // null = admin grant
            $table->timestamp('paused_at')->nullable(); // off switch: ingest stops storing within a minute
            $table->timestamp('cancels_at')->nullable(); // cancelled in Stripe; runs until this date
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->index(['ingest_key_id', 'ended_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('traffic_subscriptions');
    }
};
