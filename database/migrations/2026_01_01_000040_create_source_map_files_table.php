<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * JavaScript source maps and minified files uploaded per project and release. The
 * bytes live on a private disk (config bliptrace.source_maps.disk); this table holds
 * where, and the name frames are matched by ("~/assets/app.min.js").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('source_map_files', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('release', 200);
            $table->string('name', 500);              // "~/assets/app.min.js" or a full URL
            $table->string('kind', 16);               // SourceFileKind
            $table->string('map_name', 500)->nullable(); // minified file: its sourceMappingURL, resolved
            $table->string('disk', 64);
            $table->string('path', 255);
            $table->unsignedBigInteger('size');
            $table->char('checksum', 64);             // sha256 of the contents
            $table->timestamps();

            $table->unique(['project_id', 'release', 'name']);
            $table->index(['project_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('source_map_files');
    }
};
