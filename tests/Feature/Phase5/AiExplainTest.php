<?php

declare(strict_types=1);

use Bliptrace\Core\Actions\ExplainIssue;
use Bliptrace\Core\Actions\SetAccountAi;
use Bliptrace\Core\Ai\AiException;
use Bliptrace\Core\Ai\AnthropicIssueExplainer;
use Bliptrace\Core\Ai\ArrayIssueExplainer;
use Bliptrace\Core\Contracts\IssueExplainer;
use Bliptrace\Core\Contracts\OccurrenceWriter;
use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\Issue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('bliptrace.ai.enabled', true);
    $this->explainer = new ArrayIssueExplainer;
    app()->instance(IssueExplainer::class, $this->explainer);

    $this->account = Account::create(['name' => 'Acme']);
    app(SetAccountAi::class)($this->account, true, 7);
    $project = $this->account->projects()->create(['name' => 'Shop']);
    $this->issue = $project->issues()->create([
        'fingerprint' => 'fp', 'type' => 'TypeError', 'message' => 'Cannot read id of undefined for jane@example.com',
        'environment' => 'production', 'release' => '2.1.0', 'occurrences_count' => 12,
    ]);

    app(OccurrenceWriter::class)->record([
        'project_id' => $project->id, 'issue_uuid' => $this->issue->uuid, 'fingerprint' => 'fp',
        'event_id' => (string) Str::uuid(), 'level' => 'error', 'message' => 'x',
        'occurred_at' => now()->subMinute()->format('Y-m-d H:i:s.v\Z'),
        'payload' => [
            'exception' => ['type' => 'TypeError', 'frames' => [
                ['file' => 'app/checkout.js', 'line' => 42, 'function' => 'submitOrder', 'context' => ['secret code']],
                ['file' => 'app/cart.js', 'line' => 7, 'function' => 'loadCart'],
            ]],
            'request' => ['headers' => ['Authorization' => 'Bearer abc'], 'body' => 'card=4111111111111111'],
            'context' => ['user' => ['email' => 'jane@example.com']],
        ],
    ]);

    RateLimiter::clear('bliptrace-ai-explain:'.$this->account->id);
});

it('explains an issue, stores the answer and sends only scrubbed error context', function (): void {
    $explanation = app(ExplainIssue::class)($this->issue);

    $sent = $this->explainer->calls[0];
    $stored = Issue::find($this->issue->id);

    expect($explanation->summary)->toBe('A summary.')
        ->and($stored->aiExplanation()?->likelyCause)->toBe('A likely cause.')
        ->and($stored->ai_explained_at)->not->toBeNull()
        ->and(array_keys($sent))->toBe(['exception_type', 'message', 'culprit', 'level', 'environment', 'release', 'occurrences', 'first_seen', 'last_seen', 'frames'])
        ->and($sent['frames'])->toBe([
            ['file' => 'app/checkout.js', 'line' => 42, 'function' => 'submitOrder'],
            ['file' => 'app/cart.js', 'line' => 7, 'function' => 'loadCart'],
        ])
        ->and(json_encode($sent))->not->toContain('jane@example.com')
        ->not->toContain('Bearer abc')
        ->not->toContain('4111111111111111')
        ->not->toContain('secret code');
});

it('refuses when AI is switched off for the installation', function (): void {
    config()->set('bliptrace.ai.enabled', false);

    app(ExplainIssue::class)($this->issue);
})->throws(AiException::class, 'turned off');

it('refuses until an account owner opts in', function (): void {
    app(SetAccountAi::class)($this->account, false);

    expect($this->account->fresh()->ai_enabled_at)->toBeNull();

    app(ExplainIssue::class)($this->issue->fresh());
})->throws(AiException::class, 'account owner');

it('limits explanations per account per hour', function (): void {
    config()->set('bliptrace.ai.per_account_per_hour', 2);
    $explain = app(ExplainIssue::class);

    $explain($this->issue);
    $explain($this->issue);

    expect(fn () => $explain($this->issue))->toThrow(AiException::class, 'Too many')
        ->and($this->explainer->calls)->toHaveCount(2);
});

it('keeps the opt-in time and user when turned on again', function (): void {
    $first = $this->account->fresh()->ai_enabled_at;

    $this->travel(1)->hours();
    app(SetAccountAi::class)($this->account, true, 99);

    expect($this->account->fresh()->ai_enabled_at->equalTo($first))->toBeTrue()
        ->and($this->account->fresh()->ai_enabled_by)->toBe(7);
});

it('calls the Messages API with structured output and reads the JSON answer', function (): void {
    Http::fake(['api.anthropic.com/v1/messages' => Http::response([
        'model' => 'claude-sonnet-5-5', 'stop_reason' => 'end_turn',
        'content' => [['type' => 'text', 'text' => json_encode(['summary' => 'S', 'likely_cause' => 'C', 'suggested_fix' => 'F'])]],
    ])]);

    $answer = (new AnthropicIssueExplainer('sk-test'))->explain(['exception_type' => 'TypeError']);

    expect($answer->toArray())->toBe(['summary' => 'S', 'likely_cause' => 'C', 'suggested_fix' => 'F', 'model' => 'claude-sonnet-5-5']);
    Http::assertSent(fn (Request $r) => $r->hasHeader('x-api-key', 'sk-test')
        && $r->hasHeader('anthropic-version', AnthropicIssueExplainer::API_VERSION)
        && $r->hasHeader('anthropic-beta', AnthropicIssueExplainer::FALLBACK_BETA)
        && $r['model'] === 'claude-sonnet-5-5'
        && $r['fallbacks'] === 'default'
        && $r['output_config']['format']['type'] === 'json_schema'
        && ! isset($r['tool_choice'], $r['temperature'])
        && str_contains($r['messages'][0]['content'], 'TypeError'));
});

it('sends no fallbacks when they are turned off', function (): void {
    Http::fake(['*' => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => '{"summary":"S","likely_cause":"C","suggested_fix":"F"}']]])]);

    AnthropicIssueExplainer::fromConfig(['api_key' => 'k', 'fallbacks' => ''])->explain([]);

    Http::assertSent(fn (Request $r) => ! isset($r['fallbacks']) && ! $r->hasHeader('anthropic-beta'));
});

it('turns provider failures into safe messages', function (array $response, int $status, string $message): void {
    Http::fake(['*' => Http::response($response, $status)]);

    expect(fn () => (new AnthropicIssueExplainer('k'))->explain([]))->toThrow(AiException::class, $message);
})->with([
    'bad key' => [['error' => ['type' => 'authentication_error']], 401, 'rejected the API key'],
    'rate limited' => [['error' => ['type' => 'rate_limit_error']], 429, 'busy'],
    'overloaded' => [['error' => ['type' => 'overloaded_error']], 529, 'unavailable'],
    'refusal' => [['stop_reason' => 'refusal', 'content' => []], 200, 'declined'],
    'cut off' => [['stop_reason' => 'max_tokens', 'content' => []], 200, 'cut off'],
    'not json' => [['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'hello']]], 200, 'could not be read'],
]);

it('needs an API key', function (): void {
    (new AnthropicIssueExplainer(''))->explain([]);
})->throws(AiException::class, 'API key is missing');
