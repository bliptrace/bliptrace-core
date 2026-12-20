<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-account opt-in for AI explanations: issue details go to a third-party model
 * provider, so an account owner has to turn it on. Null = off. `ai_enabled_by` is
 * the app's user id (no foreign key: users live in the web app, not in core).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table): void {
            $table->timestamp('ai_enabled_at')->nullable();
            $table->unsignedBigInteger('ai_enabled_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table): void {
            $table->dropColumn(['ai_enabled_at', 'ai_enabled_by']);
        });
    }
};
