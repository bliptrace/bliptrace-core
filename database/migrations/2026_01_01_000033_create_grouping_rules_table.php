<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-project grouping rules that override the default fingerprint, evaluated in
 * position order (first match wins) by the Go ingest API and by core's RecordOccurrence.
 * Patterns are RE2-compatible regular expressions (see Bliptrace\Core\Grouping\SafeRegex).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grouping_rules', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->string('name', 120);
            $table->string('match_field', 32);       // GroupingMatch
            $table->string('match_tag', 64)->nullable(); // tag name when match_field = tag
            $table->string('pattern', 255);
            $table->string('action', 16);            // GroupingAction
            $table->string('group_as', 120)->nullable(); // action = group
            $table->string('split_by', 80)->nullable();  // action = split
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            $table->index(['project_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grouping_rules');
    }
};
