<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Incidents written by people for a status page, each with a timeline of updates.
 * Not the same as `incidents` (MTTR tracking of issues).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('status_incidents', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('status_page_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->string('impact');                 // StatusLevel: degraded or outage
            $table->string('status');                 // StatusIncidentStatus
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['status_page_id', 'resolved_at']);
        });

        Schema::create('status_incident_updates', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('status_incident_id')->constrained()->cascadeOnDelete();
            $table->string('status');                 // StatusIncidentStatus
            $table->text('message');
            $table->timestamps();

            $table->index(['status_incident_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('status_incident_updates');
        Schema::dropIfExists('status_incidents');
    }
};
