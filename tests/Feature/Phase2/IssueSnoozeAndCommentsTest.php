<?php

declare(strict_types=1);

use Bliptrace\Core\Actions\AddIssueComment;
use Bliptrace\Core\Actions\AssignIssue;
use Bliptrace\Core\Actions\SetIssueStatus;
use Bliptrace\Core\Actions\SnoozeIssue;
use Bliptrace\Core\Actions\WakeSnoozedIssues;
use Bliptrace\Core\Enums\IssueStatus;
use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\Issue;
use Bliptrace\Core\Queries\IssueTimeline;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function snoozeIssue(int $count = 10): Issue
{
    $project = Account::create(['name' => 'DevHub'])->projects()->create(['name' => 'P']);

    return $project->issues()->create([
        'fingerprint' => 'fp', 'type' => 'E', 'occurrences_count' => $count, 'first_seen_at' => now()->subDay(),
    ]);
}

it('snoozes until a time and wakes once it passes', function (): void {
    $issue = app(SnoozeIssue::class)(snoozeIssue(), now()->addHour());

    expect($issue->status)->toBe(IssueStatus::Muted)
        ->and($issue->isSnoozed())->toBeTrue()
        ->and(app(WakeSnoozedIssues::class)())->toBe(0);

    $this->travel(61)->minutes();

    expect(app(WakeSnoozedIssues::class)())->toBe(1);
    $issue->refresh();
    expect($issue->status)->toBe(IssueStatus::Open)
        ->and($issue->snoozed_until)->toBeNull()
        ->and($issue->isSnoozed())->toBeFalse();
});

it('wakes after N more occurrences, counted from the snooze', function (): void {
    $issue = app(SnoozeIssue::class)(snoozeIssue(10), occurrences: 5);
    expect($issue->snooze_baseline)->toBe(10);

    $issue->update(['occurrences_count' => 14]);
    expect(app(WakeSnoozedIssues::class)())->toBe(0);

    $issue->update(['occurrences_count' => 15]);
    expect(app(WakeSnoozedIssues::class)())->toBe(1)
        ->and($issue->refresh()->status)->toBe(IssueStatus::Open)
        ->and($issue->snooze_threshold)->toBeNull();
});

it('never wakes a plain mute', function (): void {
    $issue = app(SetIssueStatus::class)(snoozeIssue(), IssueStatus::Muted);
    $issue->update(['occurrences_count' => 1000]);

    expect(app(WakeSnoozedIssues::class)())->toBe(0)
        ->and($issue->refresh()->status)->toBe(IssueStatus::Muted);
});

it('ends a snooze on any explicit status change', function (): void {
    $issue = app(SnoozeIssue::class)(snoozeIssue(), now()->addDay(), 3);
    $issue = app(SetIssueStatus::class)($issue, IssueStatus::Muted);

    expect($issue->isSnoozed())->toBeFalse()
        ->and($issue->snoozed_until)->toBeNull()
        ->and($issue->snooze_baseline)->toBeNull();
});

it('rejects a snooze in the past or below one occurrence', function (?int $minutes, ?int $count): void {
    app(SnoozeIssue::class)(snoozeIssue(), $minutes === null ? null : now()->addMinutes($minutes), $count);
})->with([
    'past time' => [-1, null],
    'zero occurrences' => [null, 0],
])->throws(InvalidArgumentException::class);

it('runs the wake command', function (): void {
    app(SnoozeIssue::class)(snoozeIssue(), now()->addMinute());
    $this->travel(2)->minutes();

    $this->artisan('bliptrace:issues:wake')->expectsOutputToContain('Reopened 1')->assertSuccessful();
});

it('adds comments and rejects empty or oversized bodies', function (): void {
    $issue = snoozeIssue();
    $comment = app(AddIssueComment::class)($issue, 7, '  Looking into it  ');

    expect($comment->body)->toBe('Looking into it')
        ->and($comment->user_id)->toBe(7)
        ->and($issue->comments()->count())->toBe(1);

    expect(fn () => app(AddIssueComment::class)($issue, 7, '   '))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(AddIssueComment::class)($issue, 7, str_repeat('a', 5001)))->toThrow(InvalidArgumentException::class);
});

it('builds a newest-first timeline of status changes, assignment and comments', function (): void {
    $issue = snoozeIssue();
    $this->travel(1)->minutes();
    app(SetIssueStatus::class)($issue, IssueStatus::Acknowledged);
    $this->travel(1)->minutes();
    app(AssignIssue::class)($issue, 42);
    $this->travel(1)->minutes();
    app(AddIssueComment::class)($issue, 42, 'Fix is in review');

    $kinds = array_column(app(IssueTimeline::class)($issue->refresh()), 'kind');
    expect($kinds)->toBe(['comment', 'assigned', 'status', 'first_seen']);

    $status = collect(app(IssueTimeline::class)($issue))->firstWhere('kind', 'status');
    expect($status['from'])->toBe('open')->and($status['to'])->toBe('acknowledged');
});
