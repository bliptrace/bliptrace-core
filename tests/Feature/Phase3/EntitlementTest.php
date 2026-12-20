<?php

declare(strict_types=1);

use Bliptrace\Core\Actions\InviteMember;
use Bliptrace\Core\Actions\SwitchEndpoint;
use Bliptrace\Core\Contracts\EndpointResolver;
use Bliptrace\Core\Contracts\EntitlementGate;
use Bliptrace\Core\Enums\ProjectRole;
use Bliptrace\Core\Exceptions\EntitlementDeniedException;
use Bliptrace\Core\Exceptions\SeatLimitException;
use Bliptrace\Core\Models\Account;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function account(array $entitlement = []): Account
{
    $account = Account::create(['name' => 'DevHub']);
    $account->entitlement()->create($entitlement);

    return $account;
}

it('denies custom capability on the default tier', function (): void {
    $account = account();
    expect(app(EntitlementGate::class)->allows($account->id, 'custom_api'))->toBeFalse();
});

it('allows custom_api when unlocked + flagged', function (): void {
    $account = account(['custom_api' => true, 'granted_at' => now()]);
    expect(app(EntitlementGate::class)->allows($account->id, 'custom_api'))->toBeTrue()
        ->and(app(EntitlementGate::class)->allows($account->id, 'custom_mcp'))->toBeFalse();
});

it('allows AI explanations only with the Business (custom MCP) unlock', function (): void {
    $gate = app(EntitlementGate::class);

    expect($gate->allows(account()->id, 'ai_explain'))->toBeFalse()
        ->and($gate->allows(account(['custom_api' => true, 'granted_at' => now()])->id, 'ai_explain'))->toBeFalse()
        ->and($gate->allows(account(['custom_mcp' => true, 'granted_at' => now()])->id, 'ai_explain'))->toBeTrue();
});

it('counts seats remaining (owner seat is free)', function (): void {
    $account = account(['seats' => 2]);
    $project = $account->projects()->create(['name' => 'P']);
    $gate = app(EntitlementGate::class);

    expect($gate->seatsRemaining($account->id))->toBe(2);

    // The owner does not consume a seat.
    app(InviteMember::class)($project, 1001, ProjectRole::Owner);
    expect($gate->seatsRemaining($account->id))->toBe(2);

    // A team member does.
    app(InviteMember::class)($project, 1002, ProjectRole::Member);
    expect($gate->seatsRemaining($account->id))->toBe(1);
});

it('blocks invites when seats are exhausted (owner excluded)', function (): void {
    $account = account(['seats' => 1]);
    $project = $account->projects()->create(['name' => 'P']);
    app(InviteMember::class)($project, 1000, ProjectRole::Owner); // free
    app(InviteMember::class)($project, 1001); // member — consumes the only seat

    expect(fn () => app(InviteMember::class)($project, 1002))
        ->toThrow(SeatLimitException::class);
});

it('switches a project to a dedicated endpoint only when entitled', function (): void {
    $account = account(['custom_api' => true, 'granted_at' => now()]);
    $project = $account->projects()->create(['name' => 'P']);
    $resolver = app(EndpointResolver::class);

    expect($resolver->resolve($project->id, 'api'))->toBe(config('bliptrace.endpoints.api'));

    app(SwitchEndpoint::class)($project, 'api', 'https://dedicated.example/ingest');
    expect($resolver->resolve($project->fresh()->id, 'api'))->toBe('https://dedicated.example/ingest');
});

it('refuses to switch endpoint without entitlement', function (): void {
    $account = account(); // not unlocked
    $project = $account->projects()->create(['name' => 'P']);

    expect(fn () => app(SwitchEndpoint::class)($project, 'api', 'https://x/'))
        ->toThrow(EntitlementDeniedException::class);
});
