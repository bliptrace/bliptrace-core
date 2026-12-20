<?php

declare(strict_types=1);

namespace Bliptrace\Core\SourceMaps;

use Bliptrace\Core\Contracts\Scrubber;
use Bliptrace\Core\Enums\SourceFileKind;
use Bliptrace\Core\Models\SourceMapFile;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Maps minified JavaScript stack frames back to the original source, at read time,
 * using the source maps uploaded for the occurrence's release.
 *
 * A frame is matched by its file: first an uploaded minified file (whose
 * sourceMappingURL names the map), else a map uploaded as "<file>.map". Only frames
 * with a column are mapped: a minified bundle is usually one line, so a line alone
 * would point anywhere. Anything that cannot be mapped is returned unchanged.
 *
 * Results are cached per map checksum and position, so a stack trace viewed again
 * does not parse its maps again.
 */
class Symbolicator
{
    /** @var array<int, SourceMapConsumer|null> parsed maps by file id, for this request */
    private array $consumers = [];

    public function __construct(
        private readonly Scrubber $scrubber,
        private readonly Cache $cache,
    ) {}

    /**
     * Symbolicates the frames of a stored occurrence payload (a v1 envelope). Frame
     * columns are read from context.frame_columns (Sentry SDK traffic carries them).
     *
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    public function forPayload(int $projectId, array $payload): array
    {
        $exception = is_array($payload['exception'] ?? null) ? $payload['exception'] : [];
        $frames = array_values(array_filter(
            is_array($exception['frames'] ?? null) ? $exception['frames'] : [],
            'is_array',
        ));
        $runtime = is_array($payload['runtime'] ?? null) ? ($payload['runtime']['name'] ?? null) : null;
        $release = is_string($payload['release'] ?? null) ? $payload['release'] : null;
        $context = is_array($payload['context'] ?? null) ? $payload['context'] : [];
        $columns = is_array($context['frame_columns'] ?? null) ? array_values($context['frame_columns']) : [];

        if ($runtime !== 'javascript') {
            return $frames;
        }

        return $this->symbolicate($projectId, $release, $frames, array_map(
            static fn (mixed $c): int => is_numeric($c) ? (int) $c : 0,
            $columns,
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $frames  innermost first
     * @param  list<int>  $columns  1-based columns, index-aligned with $frames (0 = unknown)
     * @return list<array<string, mixed>> the frames; a mapped one has "symbolicated" => true
     *                                    and its minified position under "minified"
     */
    public function symbolicate(int $projectId, ?string $release, array $frames, array $columns): array
    {
        if ($release === null || $release === '' || $frames === []) {
            return $frames;
        }

        try {
            $files = $this->filesFor($projectId, $release, $frames, $columns);
            if ($files === []) {
                return $frames;
            }

            foreach ($frames as $i => $frame) {
                $column = $columns[$i] ?? 0;
                $line = is_numeric($frame['line'] ?? null) ? (int) $frame['line'] : 0;
                $file = is_string($frame['file'] ?? null) ? $frame['file'] : '';
                if ($column < 1 || $line < 1 || $file === '') {
                    continue;
                }
                $map = $this->mapFor($file, $files);
                if ($map === null) {
                    continue;
                }
                $original = $this->lookup($map, $line, $column);
                if ($original !== null) {
                    $frames[$i] = $this->apply($frame, $original, $line, $column);
                }
            }
        } catch (Throwable $e) {
            Log::warning('Source map symbolication failed; showing minified frames.', ['error' => $e->getMessage()]);
        }

        return $frames;
    }

    /**
     * Every uploaded file the frames could need, keyed by name: the frames' own files,
     * "<file>.map", and the maps the minified files point at.
     *
     * @param  list<array<string, mixed>>  $frames
     * @param  list<int>  $columns
     * @return array<string, SourceMapFile>
     */
    private function filesFor(int $projectId, string $release, array $frames, array $columns): array
    {
        $names = [];
        foreach ($frames as $i => $frame) {
            if (($columns[$i] ?? 0) < 1 || ! is_string($frame['file'] ?? null)) {
                continue;
            }
            foreach (SourceFileName::candidates($frame['file']) as $name) {
                $names[$name] = true;
                $names[$name.'.map'] = true;
            }
        }
        if ($names === []) {
            return [];
        }

        $files = $this->query($projectId, $release, array_keys($names));

        $maps = [];
        foreach ($files as $file) {
            if ($file->kind === SourceFileKind::Minified && $file->map_name !== null && ! isset($files[$file->map_name])) {
                foreach (SourceFileName::candidates($file->map_name) as $name) {
                    $maps[$name] = true;
                }
            }
        }
        if ($maps !== []) {
            $files += $this->query($projectId, $release, array_keys($maps));
        }

        return $files;
    }

    /**
     * @param  list<string>  $names
     * @return array<string, SourceMapFile>
     */
    private function query(int $projectId, string $release, array $names): array
    {
        return SourceMapFile::query()
            ->where('project_id', $projectId)
            ->where('release', $release)
            ->whereIn('name', $names)
            ->get()
            ->keyBy('name')
            ->all();
    }

    /** @param  array<string, SourceMapFile>  $files */
    private function mapFor(string $frameFile, array $files): ?SourceMapFile
    {
        foreach (SourceFileName::candidates($frameFile) as $name) {
            $file = $files[$name] ?? null;
            if ($file?->kind === SourceFileKind::Minified && $file->map_name !== null) {
                foreach (SourceFileName::candidates($file->map_name) as $mapName) {
                    if (($files[$mapName] ?? null)?->kind === SourceFileKind::SourceMap) {
                        return $files[$mapName];
                    }
                }
            }
            if ($file?->kind === SourceFileKind::SourceMap) {
                return $file;
            }
            if (($files[$name.'.map'] ?? null)?->kind === SourceFileKind::SourceMap) {
                return $files[$name.'.map'];
            }
        }

        return null;
    }

    /**
     * @return array{source:string, line:int, column:int, name:string|null, context:array{pre:list<string>, line:string, post:list<string>}|null}|null
     */
    private function lookup(SourceMapFile $map, int $line, int $column): ?array
    {
        $key = 'bliptrace:sourcemap:'.$map->checksum.':'.$line.':'.$column;
        $ttl = (int) config('bliptrace.source_maps.cache_ttl', 86400);

        /** @var array{source:string, line:int, column:int, name:string|null, context:array{pre:list<string>, line:string, post:list<string>}|null}|false $result */
        $result = $this->cache->remember($key, $ttl, function () use ($map, $line, $column): array|false {
            $consumer = $this->consumer($map);
            $original = $consumer?->lookup($line, $column);
            if ($original === null) {
                return false;
            }

            return $original + ['context' => $this->context($consumer, $original['source'], $original['line'])];
        });

        return $result === false ? null : $result;
    }

    private function consumer(SourceMapFile $map): ?SourceMapConsumer
    {
        if (! array_key_exists($map->id, $this->consumers)) {
            $json = $map->contents();
            $this->consumers[$map->id] = $json === null ? null : SourceMapConsumer::fromJson($json);
        }

        return $this->consumers[$map->id];
    }

    /**
     * Lines around the original line, scrubbed like everything else that is returned.
     *
     * @return array{pre:list<string>, line:string, post:list<string>}|null
     */
    private function context(SourceMapConsumer $consumer, string $source, int $line): ?array
    {
        $content = $consumer->sourceContent($source);
        if ($content === null) {
            return null;
        }
        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        if (! isset($lines[$line - 1])) {
            return null;
        }
        $around = max(0, (int) config('bliptrace.source_maps.context_lines', 5));
        $start = max(0, $line - 1 - $around);
        $clip = static fn (string $l): string => mb_substr($l, 0, 300);

        $context = [
            'pre' => array_map($clip, array_slice($lines, $start, $line - 1 - $start)),
            'line' => $clip($lines[$line - 1]),
            'post' => array_map($clip, array_slice($lines, $line, $around)),
        ];
        $scrubbed = $this->scrubber->scrub($context);

        return [
            'pre' => array_values(array_map('strval', (array) ($scrubbed['pre'] ?? []))),
            'line' => (string) ($scrubbed['line'] ?? ''),
            'post' => array_values(array_map('strval', (array) ($scrubbed['post'] ?? []))),
        ];
    }

    /**
     * @param  array<string, mixed>  $frame
     * @param  array{source:string, line:int, column:int, name:string|null, context:array{pre:list<string>, line:string, post:list<string>}|null}  $original
     * @return array<string, mixed>
     */
    private function apply(array $frame, array $original, int $line, int $column): array
    {
        $source = self::displaySource($original['source']);

        $mapped = $frame;
        $mapped['file'] = $source;
        $mapped['line'] = $original['line'];
        $mapped['column'] = $original['column'] + 1;
        if ($original['name'] !== null && $original['name'] !== '') {
            $mapped['function'] = $original['name'];
        }
        if ($original['context'] !== null) {
            $mapped['context'] = $original['context'];
        } else {
            unset($mapped['context']);
        }
        if (str_contains($source, 'node_modules/')) {
            $mapped['in_app'] = false;
        }
        $mapped['symbolicated'] = true;
        $mapped['minified'] = [
            'file' => $frame['file'] ?? null,
            'line' => $line,
            'column' => $column,
            'function' => $frame['function'] ?? null,
        ];

        return $mapped;
    }

    /** "webpack://shop/./src/cart.ts" → "src/cart.ts"; "../src/cart.js" stays. */
    public static function displaySource(string $source): string
    {
        $source = (string) preg_replace('#^webpack://[^/]*/#', '', $source);

        return (string) preg_replace('#^(\./)+#', '', $source);
    }
}
