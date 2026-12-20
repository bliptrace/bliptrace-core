<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A project's link to an external issue tracker (GitHub Issues, Jira Cloud).
 * Credentials and the inbound webhook secret are stored encrypted (model casts).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tracker_connections', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('provider');                     // TrackerProvider
            $table->text('credentials');                    // encrypted:array
            $table->json('settings');                       // owner/repo, or site/project key/issue type
            $table->text('webhook_secret');                 // encrypted; signs inbound webhooks
            $table->boolean('auto_create')->default(false); // open a ticket for matching new issues
            $table->json('auto_create_filter')->nullable(); // AlertConditions filters (levels/environments/releases)
            $table->boolean('enabled')->default(true);
            $table->timestamp('last_error_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tracker_connections');
    }
};
