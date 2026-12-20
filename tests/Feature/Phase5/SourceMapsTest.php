<?php

declare(strict_types=1);

use Bliptrace\Core\Actions\DeleteSourceMapFile;
use Bliptrace\Core\Actions\PurgeProject;
use Bliptrace\Core\Actions\UploadSourceMapFile;
use Bliptrace\Core\Enums\SourceFileKind;
use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\Project;
use Bliptrace\Core\Models\SourceMapFile;
use Bliptrace\Core\SourceMaps\SourceFileName;
use Bliptrace\Core\SourceMaps\SourceMapConsumer;
use Bliptrace\Core\SourceMaps\Symbolicator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('bliptrace.source_maps.disk', 'local');
    Cache::flush();
});

function smProject(string $name = 'Shop'): Project
{
    return Account::create(['name' => 'Acct '.$name])->projects()->create(['name' => $name]);
}

function smFixture(string $file): string
{
    return (string) file_get_contents(__DIR__.'/../../Fixtures/sourcemaps/'.$file);
}

/** 1-based column of $needle in the fixture bundle's first line, from $offset. */
function smColumn(string $needle, int $offset = 0): int
{
    return strpos(explode("\n", smFixture('app.min.js'))[0], $needle, $offset) + 1;
}

/** Encodes one VLQ value, to build hand-made maps. */
function vlq(int $value): string
{
    $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';
    $v = $value < 0 ? ((-$value) << 1) | 1 : $value << 1;
    $out = '';
    do {
        $digit = $v & 31;
        $v >>= 5;
        if ($v > 0) {
            $digit |= 32;
        }
        $out .= $chars[$digit];
    } while ($v > 0);

    return $out;
}

it('decodes VLQ mappings, including negative deltas, names and later lines', function (): void {
    // line 1: col 0 → a.js 1:0; col 10 → a.js 3:4 name "total"; line 2: col 2 → b.js 2:1 (source +1, line -1, col -3)
    $mappings = vlq(0).vlq(0).vlq(0).vlq(0).','.vlq(10).vlq(0).vlq(2).vlq(4).vlq(0)
        .';'.vlq(2).vlq(1).vlq(-1).vlq(-3);
    $map = SourceMapConsumer::fromJson(json_encode([
        'version' => 3, 'sources' => ['a.js', 'b.js'], 'names' => ['total'], 'mappings' => $mappings,
        'sourceRoot' => 'src', 'sourcesContent' => ["one\ntwo\nthree", null],
    ]));

    expect($map->lookup(1, 1))->toBe(['source' => 'src/a.js', 'line' => 1, 'column' => 0, 'name' => null])
        ->and($map->lookup(1, 9))->toMatchArray(['line' => 1])
        ->and($map->lookup(1, 11))->toBe(['source' => 'src/a.js', 'line' => 3, 'column' => 4, 'name' => 'total'])
        ->and($map->lookup(1, 500))->toMatchArray(['line' => 3])
        ->and($map->lookup(2, 3))->toBe(['source' => 'src/b.js', 'line' => 2, 'column' => 1, 'name' => null])
        ->and($map->lookup(2, 1))->toBeNull()
        ->and($map->lookup(9, 1))->toBeNull()
        ->and($map->sourceContent('src/a.js'))->toBe("one\ntwo\nthree")
        ->and($map->sourceContent('src/b.js'))->toBeNull();
});

it('refuses maps it cannot use', function (string $json, string $message): void {
    expect(fn () => SourceMapConsumer::fromJson($json)->lookup(1, 1))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'not json' => ['{', 'not valid JSON'],
    'version 2' => ['{"version":2,"sources":[],"mappings":""}', 'version 3'],
    'index map' => ['{"version":3,"sections":[]}', 'Index source maps'],
    'no mappings' => ['{"version":3,"sources":[]}', 'no "mappings"'],
    'bad base64' => ['{"version":3,"sources":["a"],"mappings":"A!AA"}', 'malformed mappings'],
    'unterminated vlq' => ['{"version":3,"sources":["a"],"mappings":"g"}', 'malformed mappings'],
]);

it('names files the way frames are matched', function (): void {
    expect(SourceFileName::normalise('https://shop.example.com/assets/app.js?v=3'))->toBe('https://shop.example.com/assets/app.js')
        ->and(SourceFileName::normalise('/assets/app.js'))->toBe('~/assets/app.js')
        ->and(SourceFileName::normalise('assets/app.js'))->toBe('~/assets/app.js')
        ->and(SourceFileName::normalise('~/assets/app.js'))->toBe('~/assets/app.js')
        ->and(SourceFileName::candidates('https://shop.example.com/assets/app.js#x'))
        ->toBe(['https://shop.example.com/assets/app.js', '~/assets/app.js'])
        ->and(SourceFileName::candidates('app:///index.android.bundle'))->toBe(['app:///index.android.bundle', '~/index.android.bundle'])
        ->and(SourceFileName::resolve('~/assets/app.min.js', 'app.min.js.map'))->toBe('~/assets/app.min.js.map')
        ->and(SourceFileName::resolve('~/assets/js/app.js', '../maps/app.js.map'))->toBe('~/assets/maps/app.js.map')
        ->and(SourceFileName::resolve('https://cdn.example.com/a/app.js', '/maps/app.js.map'))->toBe('https://cdn.example.com/maps/app.js.map')
        ->and(SourceFileName::resolve('https://cdn.example.com/a/app.js', 'app.js.map'))->toBe('https://cdn.example.com/a/app.js.map')
        ->and(SourceFileName::resolve('~/a.js', 'data:application/json;base64,e30='))->toBeNull();

    expect(fn () => SourceFileName::normalise('  '))->toThrow(InvalidArgumentException::class);
});

it('uploads a minified file and its map, and replaces a file uploaded again', function (): void {
    $project = smProject();
    $upload = app(UploadSourceMapFile::class);

    $js = $upload($project, 'shop@1.0.0', '~/assets/app.min.js', smFixture('app.min.js'));
    $map = $upload($project, 'shop@1.0.0', '/assets/app.min.js.map', smFixture('app.min.js.map'));

    expect($js->kind)->toBe(SourceFileKind::Minified)
        ->and($js->map_name)->toBe('~/assets/app.min.js.map')
        ->and($map->kind)->toBe(SourceFileKind::SourceMap)
        ->and($map->name)->toBe('~/assets/app.min.js.map')
        ->and($map->checksum)->toBe(hash('sha256', smFixture('app.min.js.map')))
        ->and($map->contents())->toBe(smFixture('app.min.js.map'));

    $oldPath = $map->path;
    $again = $upload($project, 'shop@1.0.0', '~/assets/app.min.js.map', smFixture('app.min.js.map'));

    expect($again->id)->toBe($map->id)
        ->and($again->path)->not->toBe($oldPath)
        ->and(SourceMapFile::query()->where('project_id', $project->id)->count())->toBe(2);
    Storage::disk('local')->assertMissing($oldPath);
    Storage::disk('local')->assertExists($again->path);
});

it('validates uploads', function (string $release, string $name, string $contents, string $message): void {
    expect(fn () => app(UploadSourceMapFile::class)(smProject(), $release, $name, $contents))
        ->toThrow(InvalidArgumentException::class, $message);
    expect(SourceMapFile::query()->count())->toBe(0);
    expect(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'no release' => ['', '~/a.js.map', '{}', 'Give the release'],
    'empty file' => ['r', '~/a.js', '', 'empty'],
    'bad map' => ['r', '~/a.js.map', '{"version":3,"sources":["a"],"mappings":"!!"}', 'malformed mappings'],
    'json that is not a map' => ['r', '~/a.js', '{"hello":1}', 'version 3'],
    'binary minified file' => ['r', '~/a.js', "\xff\xfe\x00", 'UTF-8'],
]);

it('enforces the size and per-release limits', function (): void {
    $project = smProject();
    $upload = app(UploadSourceMapFile::class);

    config()->set('bliptrace.source_maps.max_bytes', 10);
    expect(fn () => $upload($project, 'r', '~/a.js', str_repeat('x', 11)))->toThrow(InvalidArgumentException::class, 'larger than');

    config()->set('bliptrace.source_maps.max_bytes', 1024);
    config()->set('bliptrace.source_maps.max_files_per_release', 1);
    $upload($project, 'r', '~/a.js', 'var a=1;');
    expect(fn () => $upload($project, 'r', '~/b.js', 'var b=1;'))->toThrow(InvalidArgumentException::class, 'at most 1');

    // Replacing the same name is not a new file; another release has its own budget.
    $upload($project, 'r', '~/a.js', 'var a=2;');
    $upload($project, 'r2', '~/b.js', 'var b=1;');
    expect(SourceMapFile::query()->count())->toBe(2);
});

it('symbolicates minified frames from the uploaded map, with scrubbed context lines', function (): void {
    $project = smProject();
    $upload = app(UploadSourceMapFile::class);
    $upload($project, 'shop@1.0.0', '~/assets/app.min.js', smFixture('app.min.js'));
    $upload($project, 'shop@1.0.0', '~/assets/app.min.js.map', smFixture('app.min.js.map'));

    $url = 'https://shop.example.com/assets/app.min.js?v=9';
    $frames = [
        ['file' => $url, 'line' => 1, 'function' => 't', 'in_app' => true],
        ['file' => $url, 'line' => 1, 'function' => 'n', 'in_app' => true],
        ['file' => 'https://cdn.example.com/vendor.js', 'line' => 1, 'function' => 'x', 'in_app' => false],
        ['file' => $url, 'line' => 1, 'function' => 'noColumn'],
    ];
    $columns = [smColumn('e.shipping.total'), smColumn('t(e)', smColumn('let n=')), 4, 0];

    $out = app(Symbolicator::class)->symbolicate($project->id, 'shop@1.0.0', $frames, $columns);

    expect($out[0])->toMatchArray(['file' => '../src/cart.js', 'line' => 6, 'symbolicated' => true])
        ->and($out[0]['context']['line'])->toContain('cart.shipping.total')
        ->and($out[0]['context']['pre'])->toHaveCount(5)
        ->and($out[0]['minified'])->toBe(['file' => $url, 'line' => 1, 'column' => $columns[0], 'function' => 't'])
        ->and($out[1])->toMatchArray(['file' => '../src/app.js', 'line' => 4])
        ->and($out[2])->toBe($frames[2])   // no upload for that file
        ->and($out[3])->toBe($frames[3]);  // no column: never guessed

    // Wrong release, or no release: untouched.
    expect(app(Symbolicator::class)->symbolicate($project->id, 'shop@2.0.0', $frames, $columns))->toBe($frames)
        ->and(app(Symbolicator::class)->symbolicate($project->id, null, $frames, $columns))->toBe($frames);
});

it('finds a map uploaded as <file>.map without the minified file', function (): void {
    $project = smProject();
    app(UploadSourceMapFile::class)($project, 'v1', 'https://shop.example.com/assets/app.min.js.map', smFixture('app.min.js.map'));

    $out = app(Symbolicator::class)->symbolicate($project->id, 'v1', [
        ['file' => 'https://shop.example.com/assets/app.min.js', 'line' => 1, 'function' => 't'],
    ], [smColumn('e.shipping.total')]);

    expect($out[0]['file'])->toBe('../src/cart.js');
});

it('reads frames, columns and release from a stored payload, javascript only', function (): void {
    $project = smProject();
    app(UploadSourceMapFile::class)($project, 'v1', '~/assets/app.min.js.map', smFixture('app.min.js.map'));
    $payload = [
        'runtime' => ['name' => 'javascript'],
        'release' => 'v1',
        'exception' => ['type' => 'TypeError', 'frames' => [['file' => 'https://x.test/assets/app.min.js', 'line' => 1, 'function' => 't']]],
        'context' => ['frame_columns' => [smColumn('e.shipping.total')]],
    ];

    expect(app(Symbolicator::class)->forPayload($project->id, $payload)[0]['file'])->toBe('../src/cart.js');

    $payload['runtime']['name'] = 'php';
    expect(app(Symbolicator::class)->forPayload($project->id, $payload)[0]['file'])->toBe('https://x.test/assets/app.min.js');
});

it('keeps other projects\' maps out and survives a missing blob', function (): void {
    $mine = smProject('Mine');
    $theirs = smProject('Theirs');
    $file = app(UploadSourceMapFile::class)($theirs, 'v1', '~/assets/app.min.js.map', smFixture('app.min.js.map'));
    $frames = [['file' => 'https://x.test/assets/app.min.js', 'line' => 1, 'function' => 't']];
    $cols = [smColumn('e.shipping.total')];

    expect(app(Symbolicator::class)->symbolicate($mine->id, 'v1', $frames, $cols))->toBe($frames);

    Storage::disk('local')->delete($file->path);
    expect(app(Symbolicator::class)->symbolicate($theirs->id, 'v1', $frames, $cols))->toBe($frames);
});

it('caches symbolicated positions so the map is not read again', function (): void {
    $project = smProject();
    $file = app(UploadSourceMapFile::class)($project, 'v1', '~/assets/app.min.js.map', smFixture('app.min.js.map'));
    $frames = [['file' => 'https://x.test/assets/app.min.js', 'line' => 1, 'function' => 't']];
    $cols = [smColumn('e.shipping.total')];

    app(Symbolicator::class)->symbolicate($project->id, 'v1', $frames, $cols);
    Storage::disk('local')->delete($file->path); // a fresh symbolicator must now rely on the cache

    expect(app(Symbolicator::class)->symbolicate($project->id, 'v1', $frames, $cols)[0]['file'])->toBe('../src/cart.js');
});

it('deletes a file with its bytes, and purges a project\'s maps', function (): void {
    $project = smProject();
    $upload = app(UploadSourceMapFile::class);
    $a = $upload($project, 'v1', '~/a.js', 'var a=1;');
    $b = $upload($project, 'v1', '~/b.js', 'var b=1;');

    app(DeleteSourceMapFile::class)($a);
    expect(SourceMapFile::query()->whereKey($a->id)->exists())->toBeFalse();
    Storage::disk('local')->assertMissing($a->path);
    Storage::disk('local')->assertExists($b->path);

    app(PurgeProject::class)($project);
    Storage::disk('local')->assertMissing($b->path);
    expect(SourceMapFile::query()->count())->toBe(0);
});

it('cleans bundler prefixes from source paths', function (string $in, string $out): void {
    expect(Symbolicator::displaySource($in))->toBe($out);
})->with([
    ['webpack://shop/./src/cart.ts', 'src/cart.ts'],
    ['./src/app.js', 'src/app.js'],
    ['../src/cart.js', '../src/cart.js'],
]);
