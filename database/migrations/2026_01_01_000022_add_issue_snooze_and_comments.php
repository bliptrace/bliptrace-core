<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Snooze ("mute until") and issue comments.
 *
 * A snoozed issue is a muted issue with a wake condition: a time, an occurrence
 * threshold counted from the moment it was snoozed, or both. A plain mute
 * leaves the three snooze columns null and never wakes on its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issues', function (Blueprint $table): void {
            $table->timestamp('snoozed_until')->nullable();
            $table->unsignedInteger('snooze_threshold')->nullable();
            $table->unsignedBigInteger('snooze_baseline')->nullable();
            $table->index(['status', 'snoozed_until']);
        });

        Schema::create('issue_comments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->text('body');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['issue_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('issue_comments');

        Schema::table('issues', function (Blueprint $table): void {
            $table->dropIndex(['status', 'snoozed_until']);
            $table->dropColumn(['snoozed_until', 'snooze_threshold', 'snooze_baseline']);
        });
    }
};
