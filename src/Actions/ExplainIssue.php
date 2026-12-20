<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Ai\AiException;
use Bliptrace\Core\Ai\IssueExplanation;
use Bliptrace\Core\Contracts\IssueExplainer;
use Bliptrace\Core\Contracts\OccurrenceStore;
use Bliptrace\Core\Contracts\Scrubber;
use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\Issue;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Ask the configured model to explain an issue, and store the answer on it.
 *
 * Runs only when AI is switched on for the installation (bliptrace.ai.enabled)
 * AND the issue's account has opted in, because the context goes to a third-party
 * model provider. Only the exception type and message, the top stack frames
 * (file, line, function), release, environment, level and counts are sent, all
 * through the Scrubber first. Request data, headers, cookies, breadcrumbs, tags
 * and user data never leave. Limited per account per hour.
 */
class ExplainIssue
{
    public function __construct(
        private readonly IssueExplainer $explainer,
        private readonly Scrubber $scrubber,
        private readonly OccurrenceStore $occurrences,
    ) {}

    /** @throws AiException */
    public function __invoke(Issue $issue): IssueExplanation
    {
        if (! (bool) config('bliptrace.ai.enabled', false)) {
            throw new AiException('AI explanations are turned off.');
        }

        $account = $issue->project->account;
        if (! self::accountOptedIn($account)) {
            throw new AiException('An account owner has to turn on AI explanations first.');
        }

        $key = 'bliptrace-ai-explain:'.$account->id;
        $perHour = max(1, (int) config('bliptrace.ai.per_account_per_hour', 20));
        if (RateLimiter::tooManyAttempts($key, $perHour)) {
            throw new AiException('Too many AI explanations this hour. Try again later.');
        }
        RateLimiter::hit($key, 3600);

        $explanation = $this->explainer->explain($this->context($issue));

        $issue->forceFill([
            'ai_explanation' => $explanation->toArray(),
            'ai_explained_at' => now(),
        ])->saveQuietly();

        return $explanation;
    }

    public static function accountOptedIn(?Account $account): bool
    {
        return $account !== null && $account->ai_enabled_at !== null;
    }

    /**
     * Exactly what is sent to the model, already scrubbed.
     *
     * @return array<string,mixed>
     */
    public function context(Issue $issue): array
    {
        return $this->scrubber->scrub([
            'exception_type' => $issue->type,
            'message' => (string) $issue->message,
            'culprit' => (string) $issue->culprit,
            'level' => $issue->level->value ?? 'error',
            'environment' => (string) $issue->environment,
            'release' => (string) $issue->release,
            'occurrences' => $issue->occurrences_count,
            'first_seen' => $issue->first_seen_at?->toIso8601String(),
            'last_seen' => $issue->last_seen_at?->toIso8601String(),
            'frames' => $this->frames($issue),
        ]);
    }

    /** @return list<array{file:string,line:int|null,function:string}> top frames of the latest occurrence */
    private function frames(Issue $issue): array
    {
        $latest = null;
        foreach ($this->occurrences->forIssue($issue->uuid, 1) as $row) {
            $latest = $row;
            break;
        }

        $payload = $latest['payload'] ?? null;
        $payload = is_string($payload) ? json_decode($payload, true) : $payload;
        $frames = is_array($payload) ? ($payload['exception']['frames'] ?? []) : [];
        if (! is_array($frames)) {
            return [];
        }

        $out = [];
        foreach (array_slice(array_values($frames), 0, max(1, (int) config('bliptrace.ai.max_frames', 15))) as $frame) {
            if (! is_array($frame)) {
                continue;
            }
            $out[] = [
                'file' => mb_substr(is_string($frame['file'] ?? null) ? $frame['file'] : '', 0, 300),
                'line' => is_numeric($frame['line'] ?? null) ? (int) $frame['line'] : null,
                'function' => mb_substr(is_string($frame['function'] ?? null) ? $frame['function'] : '', 0, 200),
            ];
        }

        return $out;
    }
}
