<?php

declare(strict_types=1);

namespace Bliptrace\Core\Grouping;

use Bliptrace\Core\Enums\GroupingAction;
use Bliptrace\Core\Enums\GroupingMatch;
use Bliptrace\Core\Models\GroupingRule;

/**
 * Applies grouping rules to an envelope. The Go ingest API (internal/grouping) mirrors
 * this exactly — same fields, same first-match-wins order, same fingerprint formulas —
 * so a rule groups an occurrence the same way however it was recorded. Change both
 * together.
 */
final class GroupingRuleMatcher
{
    /**
     * @param  iterable<GroupingRule>  $rules  in evaluation order
     * @param  array<string,mixed>  $envelope  the scrubbed envelope
     */
    public function firstMatch(iterable $rules, array $envelope): ?GroupingRule
    {
        foreach ($rules as $rule) {
            if ($rule->enabled && $this->matches($rule, $envelope)) {
                return $rule;
            }
        }

        return null;
    }

    /** @param array<string,mixed> $envelope */
    public function matches(GroupingRule $rule, array $envelope): bool
    {
        $exception = is_array($envelope['exception'] ?? null) ? $envelope['exception'] : [];

        return match ($rule->match_field) {
            GroupingMatch::ExceptionType => SafeRegex::matches($rule->pattern, self::string($exception['type'] ?? '')),
            GroupingMatch::Message => SafeRegex::matches($rule->pattern, self::string($exception['message'] ?? '')),
            GroupingMatch::Path => $this->anyFrame($rule->pattern, $exception['frames'] ?? []),
            GroupingMatch::Tag => $this->tag($rule->pattern, $envelope, (string) $rule->match_tag),
        };
    }

    /**
     * The fingerprint a matching rule gives the occurrence, or null to ignore it.
     *
     * @param  array<string,mixed>  $envelope
     */
    public function fingerprint(GroupingRule $rule, int $projectId, string $default, array $envelope): ?string
    {
        return match ($rule->action) {
            GroupingAction::Ignore => null,
            GroupingAction::Group => self::hash([(string) $projectId, 'rule', (string) $rule->group_as]),
            GroupingAction::Split => self::hash([$default, 'split', self::splitValue((string) $rule->split_by, $envelope)]),
        };
    }

    /** @param array<string,mixed> $envelope */
    public static function splitValue(string $splitBy, array $envelope): string
    {
        $exception = is_array($envelope['exception'] ?? null) ? $envelope['exception'] : [];

        if (str_starts_with($splitBy, 'tag:')) {
            $tags = is_array($envelope['tags'] ?? null) ? $envelope['tags'] : [];

            return self::string($tags[substr($splitBy, 4)] ?? '');
        }

        return match ($splitBy) {
            'environment' => self::string($envelope['environment'] ?? ''),
            'release' => self::string($envelope['release'] ?? ''),
            'message' => self::string($exception['message'] ?? ''),
            default => '',
        };
    }

    private function anyFrame(string $pattern, mixed $frames): bool
    {
        if (! is_array($frames)) {
            return false;
        }

        foreach ($frames as $frame) {
            if (is_array($frame) && SafeRegex::matches($pattern, self::string($frame['file'] ?? ''))) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string,mixed> $envelope */
    private function tag(string $pattern, array $envelope, string $name): bool
    {
        $tags = is_array($envelope['tags'] ?? null) ? $envelope['tags'] : [];

        return array_key_exists($name, $tags) && SafeRegex::matches($pattern, self::string($tags[$name]));
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /** @param list<string> $parts */
    private static function hash(array $parts): string
    {
        return hash('sha256', implode("\x1f", $parts));
    }
}
