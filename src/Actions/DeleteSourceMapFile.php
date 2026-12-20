<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Models\SourceMapFile;
use Illuminate\Support\Facades\Storage;

/** Delete an uploaded source file: the row, then its stored bytes. */
class DeleteSourceMapFile
{
    public function __invoke(SourceMapFile $file): void
    {
        $disk = $file->disk;
        $path = $file->path;

        $file->delete();
        Storage::disk($disk)->delete($path);
    }
}
