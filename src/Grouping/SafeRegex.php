<?php

declare(strict_types=1);

namespace Bliptrace\Core\Grouping;

/**
 * Grouping-rule patterns run on the ingest hot path in Go, whose regexp package (RE2)
 * guarantees linear time. This validator accepts only the syntax RE2 and PCRE read the
 * same way, so a pattern that previews in PHP behaves identically at ingest and can
 * never backtrack catastrophically there: no backreferences, lookaround, atomic groups,
 * possessive quantifiers, recursion, conditionals, comments, or PCRE-only escapes, and
 * repetition counts of at most 1000 (RE2's limit).
 */
final class SafeRegex
{
    public const MAX_REPEAT = 1000;

    /** Unescaped sequences RE2 refuses or reads differently from PCRE. */
    private const FORBIDDEN_ESCAPES = [
        '1', '2', '3', '4', '5', '6', '7', '8', '9', // backreferences
        'k', 'g',                                     // named / relative backreferences
        'G', 'K', 'R', 'X', 'C', 'N', 'h', 'H', 'v', 'V', 'e', 'c', 'Z', 'o', 'u', 'U', 'L', 'l', 'E', 'Q',
    ];

    /** Delimiter for preg_*: a control character that validated patterns cannot contain. */
    private const DELIMITER = "\x01";

    /** The error message for $pattern, or null when it is safe and compiles. */
    public static function error(string $pattern, int $maxLength = 255): ?string
    {
        if ($pattern === '') {
            return 'Enter a pattern.';
        }

        if (mb_strlen($pattern) > $maxLength) {
            return "The pattern must be at most {$maxLength} characters.";
        }

        if (preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $pattern) === 1) {
            return 'The pattern contains a control character.';
        }

        $length = strlen($pattern);
        for ($i = 0; $i < $length; $i++) {
            $char = $pattern[$i];

            if ($char === '\\') {
                $next = $pattern[$i + 1] ?? '';
                if (in_array($next, self::FORBIDDEN_ESCAPES, true)) {
                    return "The escape \\{$next} is not supported (patterns use RE2 syntax).";
                }
                $i++; // skip the escaped character

                continue;
            }

            if ($char === '(' && ($pattern[$i + 1] ?? '') === '?') {
                $error = self::groupError(substr($pattern, $i + 2));
                if ($error !== null) {
                    return $error;
                }

                continue;
            }

            if (in_array($char, ['*', '+', '?', '}'], true) && in_array($pattern[$i + 1] ?? '', ['+'], true)) {
                return 'Possessive quantifiers (such as a++) are not supported.';
            }
        }

        if (preg_match_all('/(?<!\\\\)\{(\d+)(?:,(\d*))?\}/', $pattern, $repeats, PREG_SET_ORDER) > 0) {
            foreach ($repeats as $repeat) {
                if ((int) $repeat[1] > self::MAX_REPEAT || (($repeat[2] ?? '') !== '' && (int) $repeat[2] > self::MAX_REPEAT)) {
                    return 'A repetition count may be at most '.self::MAX_REPEAT.'.';
                }
            }
        }

        if (@preg_match(self::wrap($pattern), '') === false) {
            return 'The pattern is not a valid regular expression.';
        }

        return null;
    }

    /** The pattern as a PCRE expression with the same meaning as in RE2. */
    public static function wrap(string $pattern): string
    {
        return self::DELIMITER.$pattern.self::DELIMITER.'u';
    }

    public static function matches(string $pattern, string $subject): bool
    {
        return @preg_match(self::wrap($pattern), $subject) === 1;
    }

    /** What follows "(?": only non-capturing, named groups and the flags i, m, s, U. */
    private static function groupError(string $rest): ?string
    {
        if (str_starts_with($rest, ':')) {
            return null;
        }

        if (preg_match('/^P?<[A-Za-z_][A-Za-z0-9_]*>/', $rest) === 1) {
            return null;
        }

        if (preg_match('/^[imsU]*(?:-[imsU]+)?[:)]/', $rest) === 1 && preg_match('/^[:)]/', $rest) !== 1) {
            return null;
        }

        return match (true) {
            str_starts_with($rest, '='), str_starts_with($rest, '!'),
            str_starts_with($rest, '<='), str_starts_with($rest, '<!') => 'Lookahead and lookbehind are not supported.',
            str_starts_with($rest, '>') => 'Atomic groups are not supported.',
            str_starts_with($rest, '#') => 'Comments are not supported.',
            str_starts_with($rest, '(') => 'Conditionals are not supported.',
            default => 'This group syntax is not supported (patterns use RE2 syntax).',
        };
    }
}
