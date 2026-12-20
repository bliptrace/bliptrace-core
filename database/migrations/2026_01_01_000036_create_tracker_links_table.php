<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Issue ↔ external ticket (GitHub issue number, Jira key), one per issue per connection. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tracker_links', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tracker_connection_id')->constrained()->cascadeOnDelete();
            $table->string('external_id');              // "123" (GitHub) or "OPS-42" (Jira)
            $table->string('external_url', 2048);
            $table->string('external_state')->default('open'); // open | closed, last known
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['tracker_connection_id', 'issue_id']);
            $table->unique(['tracker_connection_id', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tracker_links');
    }
};
