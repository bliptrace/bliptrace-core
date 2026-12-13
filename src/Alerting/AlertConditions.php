<?php

declare(strict_types=1);

namespace Bliptrace\Core\Alerting;

use BackedEnum;
use Bliptrace\Core\Models\Issue;

/**
 * The typed view of an AlertRule's `conditions` JSON.
 *
 * Filters (`levels`, `environments`, `releases`) narrow which issues a rule fires for;
 * an empty list means "any". They match the issue's own columns, i.e. the level,
 * environment and release it was first seen with.
 *
 * A `threshold` turns the rule into a spike alert: it fires when the issue has at least
 * `threshold` occurrences in the last `window_minutes`, then stays quiet for
 * `cooldown_minutes` (defaults to the window) so a sustained spike alerts once per
 * window instead of on every scan.
 */
final readonly class AlertConditions
{
    public const DEFAULT_WINDOW_MINUTES = 60;

    public const MAX_WINDOW_MINUTES = 10080; // 7 days

    /**
     * @param  list<string>  $levels
     * @param  list<string>  $environments
     * @param  list<string>  $releases
     */
    public function __construct(
        public array $levels = [],
        public array $environments = [],
        public array $releases = [],
        public ?int $threshold = null,
        public int $windowMinutes = self::DEFAULT_WINDOW_MINUTES,
        public ?int $cooldownMinutes = null,
    ) {}

    /** @param  array<string,mixed>|null  $conditions */
    public static function fromArray(?array $conditions): self
    {
        $conditions ??= [];

        $threshold = isset($conditions['threshold']) && (int) $conditions['threshold'] > 0
            ? (int) $conditions['threshold']
            : null;

        $window = (int) ($conditions['window_minutes'] ?? self::DEFAULT_WINDOW_MINUTES);
        $window = max(1, min(self::MAX_WINDOW_MINUTES, $window));

        $cooldown = isset($conditions['cooldown_minutes'])
            ? max(1, min(self::MAX_WINDOW_MINUTES, (int) $conditions['cooldown_minutes']))
            : null;

        return new self(
            levels: array_values(array_unique(array_map(strtolower(...), self::stringList($conditions['levels'] ?? [])))),
            environments: self::stringList($conditions['environments'] ?? []),
            releases: self::stringList($conditions['releases'] ?? []),
            threshold: $threshold,
            windowMinutes: $window,
            cooldownMinutes: $cooldown,
        );
    }

    public function isSpike(): bool
    {
        return $this->threshold !== null;
    }

    public function cooldown(): int
    {
        return $this->cooldownMinutes ?? $this->windowMinutes;
    }

    /** Whether the issue passes this rule's level / environment / release filters. */
    public function matches(Issue $issue): bool
    {
        $level = $issue->level instanceof BackedEnum ? (string) $issue->level->value : (string) $issue->level;

        return self::allows($this->levels, strtolower($level))
            && self::allows($this->environments, (string) $issue->environment)
            && self::allows($this->releases, (string) $issue->release);
    }

    /** @param  list<string>  $allowed */
    private static function allows(array $allowed, string $value): bool
    {
        return $allowed === [] || in_array($value, $allowed, true);
    }

    /** @return list<string> */
    private static function stringList(mixed $value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (! is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $item) {
            if (is_scalar($item) && ($item = trim((string) $item)) !== '') {
                $out[] = $item;
            }
        }

        return array_values(array_unique($out));
    }
}
