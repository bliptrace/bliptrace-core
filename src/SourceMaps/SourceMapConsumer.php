<?php

declare(strict_types=1);

namespace Bliptrace\Core\SourceMaps;

use InvalidArgumentException;

/**
 * Reads a version 3 source map and answers "which original position produced this
 * generated one?". Pure PHP: decodes the base64 VLQ "mappings" once into a per-line
 * segment table, then each lookup is a binary search on that line.
 *
 * Index maps ("sections") are not supported; {@see self::fromJson()} refuses them.
 */
final class SourceMapConsumer
{
    private const BASE64 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';

    /** @var array<string, int> */
    private static array $base64Index = [];

    /**
     * Segments per generated line (0-based): [genColumn, sourceIndex, origLine, origColumn, nameIndex|-1],
     * sorted by genColumn. A segment without a source is skipped.
     *
     * @var array<int, list<array{0:int,1:int,2:int,3:int,4:int}>>|null
     */
    private ?array $lines = null;

    /**
     * @param  list<string>  $sources
     * @param  list<string|null>  $sourcesContent
     * @param  list<string>  $names
     */
    private function __construct(
        private readonly string $mappings,
        private readonly array $sources,
        private readonly array $sourcesContent,
        private readonly array $names,
    ) {}

    /** @throws InvalidArgumentException when the JSON is not a usable v3 source map */
    public static function fromJson(string $json): self
    {
        try {
            $map = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidArgumentException('The source map is not valid JSON.');
        }

        if (! is_array($map) || ($map['version'] ?? null) !== 3) {
            throw new InvalidArgumentException('Only version 3 source maps are supported.');
        }
        if (isset($map['sections'])) {
            throw new InvalidArgumentException('Index source maps (with "sections") are not supported; upload one map per file.');
        }
        if (! is_string($map['mappings'] ?? null) || ! is_array($map['sources'] ?? null)) {
            throw new InvalidArgumentException('The source map has no "mappings" or "sources".');
        }

        $root = is_string($map['sourceRoot'] ?? null) ? $map['sourceRoot'] : '';
        $sources = [];
        foreach (array_values($map['sources']) as $source) {
            $source = is_string($source) ? $source : '';
            $sources[] = $root !== '' && $source !== '' && ! preg_match('#^[a-z][a-z0-9+.-]*:#i', $source)
                ? rtrim($root, '/').'/'.$source
                : $source;
        }

        $content = [];
        foreach (array_values(is_array($map['sourcesContent'] ?? null) ? $map['sourcesContent'] : []) as $c) {
            $content[] = is_string($c) ? $c : null;
        }

        $names = [];
        foreach (array_values(is_array($map['names'] ?? null) ? $map['names'] : []) as $n) {
            $names[] = is_string($n) ? $n : '';
        }

        return new self($map['mappings'], $sources, $content, $names);
    }

    /**
     * The original position for a generated one. Line and column are 1-based, as stack
     * traces report them; the result's line is 1-based and its column 0-based.
     *
     * @return array{source:string, line:int, column:int, name:string|null}|null
     */
    public function lookup(int $line, int $column): ?array
    {
        if ($line < 1) {
            return null;
        }
        $segments = $this->lines()[$line - 1] ?? [];
        if ($segments === []) {
            return null;
        }

        $col = max(0, $column - 1);
        $lo = 0;
        $hi = count($segments) - 1;
        $found = -1;
        while ($lo <= $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($segments[$mid][0] <= $col) {
                $found = $mid;
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }
        if ($found < 0) {
            return null;
        }

        [, $source, $origLine, $origColumn, $name] = $segments[$found];

        return [
            'source' => $this->sources[$source] ?? '',
            'line' => $origLine + 1,
            'column' => $origColumn,
            'name' => $name >= 0 ? ($this->names[$name] ?? null) : null,
        ];
    }

    /** The embedded original source text, when the map carries sourcesContent. */
    public function sourceContent(string $source): ?string
    {
        $index = array_search($source, $this->sources, true);

        return $index === false ? null : ($this->sourcesContent[$index] ?? null);
    }

    /** @return array<int, list<array{0:int,1:int,2:int,3:int,4:int}>> */
    private function lines(): array
    {
        return $this->lines ??= $this->decode();
    }

    /**
     * Decodes "mappings". Fields 2–5 of a segment are relative to the previous segment
     * with those fields (across lines); the generated column restarts at 0 on each line.
     *
     * @return array<int, list<array{0:int,1:int,2:int,3:int,4:int}>>
     */
    private function decode(): array
    {
        if (self::$base64Index === []) {
            foreach (str_split(self::BASE64) as $value => $char) {
                self::$base64Index[$char] = $value;
            }
        }
        $index = self::$base64Index;

        $lines = [];
        $source = $origLine = $origColumn = $name = 0;
        $sourceCount = count($this->sources);

        foreach (explode(';', $this->mappings) as $lineNo => $lineMappings) {
            $genColumn = 0;
            $segments = [];
            if ($lineMappings !== '') {
                foreach (explode(',', $lineMappings) as $segment) {
                    if ($segment === '') {
                        continue;
                    }
                    $fields = self::vlq($segment, $index);
                    if ($fields === null || $fields === []) {
                        throw new InvalidArgumentException('The source map has malformed mappings.');
                    }
                    $genColumn += $fields[0];
                    if (count($fields) < 4) {
                        continue; // a generated position with no original: nothing to map to
                    }
                    $source += $fields[1];
                    $origLine += $fields[2];
                    $origColumn += $fields[3];
                    $segName = -1;
                    if (isset($fields[4])) {
                        $name += $fields[4];
                        $segName = $name;
                    }
                    if ($source < 0 || $source >= $sourceCount || $origLine < 0 || $genColumn < 0) {
                        continue;
                    }
                    $segments[] = [$genColumn, $source, $origLine, max(0, $origColumn), $segName];
                }
            }
            if ($segments !== []) {
                usort($segments, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
                $lines[$lineNo] = $segments;
            }
        }

        return $lines;
    }

    /**
     * Decodes one segment's base64 VLQ values.
     *
     * @param  array<string, int>  $index
     * @return list<int>|null
     */
    private static function vlq(string $segment, array $index): ?array
    {
        $values = [];
        $value = 0;
        $shift = 0;
        $length = strlen($segment);
        for ($i = 0; $i < $length; $i++) {
            $digit = $index[$segment[$i]] ?? null;
            if ($digit === null || $shift > 60) {
                return null;
            }
            $value += ($digit & 31) << $shift;
            if ($digit & 32) {
                $shift += 5;

                continue;
            }
            $negative = ($value & 1) === 1;
            $value >>= 1;
            $values[] = $negative ? -$value : $value;
            $value = 0;
            $shift = 0;
        }

        return $shift === 0 ? $values : null;
    }
}
