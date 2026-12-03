<?php

declare(strict_types=1);

use Bliptrace\Core\Actions\AssignIssue;
use Bliptrace\Core\Actions\SetIssueStatus;
use Bliptrace\Core\Enums\IssueStatus;
use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\Issue;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function lifecycleIssue(): Issue
{
    $project = Account::create(['name' => 'DevHub'])->projects()->create(['name' => 'P']);

    return $project->issues()->create(['fingerprint' => 'fp', 'type' => 'E']);
}

it('resolves and reopens an issue without marking a regression', function (): void {
    $issue = lifecycleIssue();

    $resolved = app(SetIssueStatus::class)($issue, IssueStatus::Resolved);
    expect($resolved->status)->toBe(IssueStatus::Resolved)
        ->and($resolved->resolved_at)->not->toBeNull();

    $reopened = app(SetIssueStatus::class)($issue, IssueStatus::Open);
    expect($reopened->status)->toBe(IssueStatus::Open)
        ->and($reopened->resolved_at)->toBeNull()
        ->and($reopened->regressed_at)->toBeNull();
});

it('sets each lifecycle status', function (IssueStatus $status): void {
    expect(app(SetIssueStatus::class)(lifecycleIssue(), $status)->status)->toBe($status);
})->with(IssueStatus::cases());

it('assigns and unassigns an issue', function (): void {
    $issue = lifecycleIssue();

    expect(app(AssignIssue::class)($issue, 42)->assignee_user_id)->toBe(42)
        ->and(app(AssignIssue::class)($issue, null)->assignee_user_id)->toBeNull();
});
