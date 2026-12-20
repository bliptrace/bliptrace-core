<?php

declare(strict_types=1);

namespace Bliptrace\Core\Alerting;

use Bliptrace\Core\Contracts\Notifier;
use Bliptrace\Core\Contracts\OccurrenceCounter;
use Bliptrace\Core\Events\AlertDispatched;
use Bliptrace\Core\Models\AlertRule;
use Bliptrace\Core\Models\Issue;
use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * Decides when to alert (spec §7). Smart grouping is structural: a rule with no
 * threshold fires only on a NEW issue or a REGRESSION — so 1000 occurrences of an
 * already-open issue produce zero extra alerts.
 *
 * A rule carrying a `threshold` is a spike alert: it fires when the issue has at least
 * that many occurrences in its window (AlertConditions), then is held back for its
 * cooldown. Every rule first has to pass its level / environment / release filters.
 *
 * Call it for new issues, for regressions, and for issues that saw new occurrences
 * (isNew: false, regressed: false) — the last is what lets spike rules fire.
 */
class AlertDispatcher
{
    public function __construct(
        private readonly Notifier $notifier,
        private readonly ?OccurrenceCounter $counter = null,
        private readonly ?Cache $cache = null,
    ) {}

    public function dispatchFor(Issue $issue, bool $isNew, bool $regressed): ?string
    {
        $rules = AlertRule::query()->where('project_id', $issue->project_id)->where('enabled', true)->get();
        if ($rules->isEmpty()) {
            return null;
        }

        $firedEvent = null;
        $count = 0;

        foreach ($rules as $rule) {
            $conditions = AlertConditions::fromArray(is_array($rule->conditions) ? $rule->conditions : null);

            if (! $conditions->matches($issue)) {
                continue;
            }

            $event = $conditions->isSpike()
                ? $this->spike($rule, $conditions, $issue)
                : ($isNew ? 'new_issue' : ($regressed ? 'regression' : null));

            if ($event === null) {
                continue;
            }

            $this->notifier->notify($rule->channel, [
                'event' => $event,
                'message' => $this->message($event, $issue, $conditions),
                'target' => $rule->target,
                'issue' => array_filter([
                    'uuid' => $issue->uuid,
                    'type' => $issue->type,
                    'level' => $issue->level?->value,
                    'environment' => $issue->environment,
                ], fn ($value) => $value !== null),
            ]);

            $firedEvent ??= $event;
            $count++;
        }

        if ($firedEvent === null) {
            return null;
        }

        AlertDispatched::dispatch($issue, $firedEvent, $count);

        return $firedEvent;
    }

    /** 'threshold' when the spike rule should fire now, else null. */
    private function spike(AlertRule $rule, AlertConditions $conditions, Issue $issue): ?string
    {
        if ($this->countInWindow($issue, $conditions) < (int) $conditions->threshold) {
            return null;
        }

        // Without a cache there is no cooldown: fall back to the old "fire once, exactly at
        // the threshold" behaviour so a scan loop cannot repeat the alert every minute.
        if ($this->cache === null) {
            return (int) $issue->occurrences_count === (int) $conditions->threshold ? 'threshold' : null;
        }

        // add() is atomic: only the first caller inside the cooldown gets true.
        $key = sprintf('bliptrace:alert:spike:%s:%s', $rule->getKey(), $issue->getKey());

        return $this->cache->add($key, now()->toIso8601String(), $conditions->cooldown() * 60) ? 'threshold' : null;
    }

    private function countInWindow(Issue $issue, AlertConditions $conditions): int
    {
        if ($this->counter === null) {
            return (int) $issue->occurrences_count;
        }

        return $this->counter->countSince((string) $issue->uuid, now()->subMinutes($conditions->windowMinutes));
    }

    private function message(string $event, Issue $issue, AlertConditions $conditions): string
    {
        $label = match ($event) {
            'new_issue' => 'New issue',
            'regression' => 'Regression',
            'threshold' => sprintf('Spike (%d+ occurrences in %d min)', (int) $conditions->threshold, $conditions->windowMinutes),
            default => ucfirst($event),
        };

        return sprintf('[%s] %s: %s (%s)', $label, $issue->type, (string) $issue->message, $issue->uuid);
    }
}
