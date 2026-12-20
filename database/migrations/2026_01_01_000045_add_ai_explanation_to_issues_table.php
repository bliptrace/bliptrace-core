<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The latest AI explanation of an issue (summary, likely cause, suggested fix) and
 * when it was generated. Written by ExplainIssue; regenerating replaces it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issues', function (Blueprint $table): void {
            $table->json('ai_explanation')->nullable();
            $table->timestamp('ai_explained_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('issues', function (Blueprint $table): void {
            $table->dropColumn(['ai_explanation', 'ai_explained_at']);
        });
    }
};
