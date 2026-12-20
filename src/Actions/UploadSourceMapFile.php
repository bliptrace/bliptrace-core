<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Enums\SourceFileKind;
use Bliptrace\Core\Models\Project;
use Bliptrace\Core\Models\SourceMapFile;
use Bliptrace\Core\SourceMaps\SourceFileName;
use Bliptrace\Core\SourceMaps\SourceMapConsumer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Store a source map or minified file for one release of a project. Uploading the same
 * name again for the release replaces it. A source map is fully decoded here, so a bad
 * map is refused at upload instead of failing silently when a stack trace is viewed.
 */
class UploadSourceMapFile
{
    /** @throws InvalidArgumentException */
    public function __invoke(Project $project, string $release, string $name, string $contents): SourceMapFile
    {
        $release = trim($release);
        if ($release === '' || mb_strlen($release) > 200 || preg_match('/[\x00-\x1F\x7F]/', $release)) {
            throw new InvalidArgumentException('Give the release the files belong to (up to 200 characters), exactly as the SDK reports it.');
        }
        $name = SourceFileName::normalise($name);

        $size = strlen($contents);
        $max = (int) config('bliptrace.source_maps.max_bytes', 40 * 1024 * 1024);
        if ($size === 0) {
            throw new InvalidArgumentException('The file is empty.');
        }
        if ($size > $max) {
            throw new InvalidArgumentException('The file is larger than '.intdiv($max, 1024 * 1024).' MB.');
        }

        [$kind, $mapName] = $this->inspect($name, $contents);

        $existing = SourceMapFile::query()
            ->where('project_id', $project->id)->where('release', $release)->where('name', $name)
            ->first();

        if ($existing === null) {
            $limit = (int) config('bliptrace.source_maps.max_files_per_release', 500);
            $count = SourceMapFile::query()->where('project_id', $project->id)->where('release', $release)->count();
            if ($count >= $limit) {
                throw new InvalidArgumentException("A release can have at most {$limit} source files.");
            }
        }

        $disk = (string) config('bliptrace.source_maps.disk', 'local');
        $path = 'bliptrace/source-maps/'.$project->uuid.'/'.Str::uuid()->toString();
        Storage::disk($disk)->put($path, $contents);

        $old = $existing === null ? null : ['disk' => $existing->disk, 'path' => $existing->path];

        try {
            $file = DB::transaction(function () use ($existing, $project, $release, $name, $kind, $mapName, $disk, $path, $size, $contents): SourceMapFile {
                $file = $existing ?? new SourceMapFile([
                    'project_id' => $project->id,
                    'release' => $release,
                    'name' => $name,
                ]);
                $file->fill([
                    'kind' => $kind,
                    'map_name' => $mapName,
                    'disk' => $disk,
                    'path' => $path,
                    'size' => $size,
                    'checksum' => hash('sha256', $contents),
                ])->save();

                return $file;
            });
        } catch (\Throwable $e) {
            Storage::disk($disk)->delete($path);

            throw $e;
        }

        if ($old !== null) {
            Storage::disk($old['disk'])->delete($old['path']);
        }

        return $file;
    }

    /**
     * Decides what the file is. A ".map" name or a JSON body must be a valid v3 map; any
     * other file is a minified file, whose last sourceMappingURL comment names its map.
     *
     * @return array{0: SourceFileKind, 1: string|null}
     */
    private function inspect(string $name, string $contents): array
    {
        $looksLikeJson = str_starts_with(ltrim($contents), '{');
        if (str_ends_with(strtolower($name), '.map') || $looksLikeJson) {
            $consumer = SourceMapConsumer::fromJson($contents);
            $consumer->lookup(1, 1); // decodes every mapping: refuse malformed ones now

            return [SourceFileKind::SourceMap, null];
        }

        if (! mb_check_encoding($contents, 'UTF-8')) {
            throw new InvalidArgumentException('A minified file must be UTF-8 text.');
        }

        $mapName = null;
        if (preg_match_all('~//[#@]\s*sourceMappingURL=(\S+)\s*~', $contents, $m) > 0) {
            $mapName = SourceFileName::resolve($name, (string) end($m[1]));
        }

        return [SourceFileKind::Minified, $mapName];
    }
}
