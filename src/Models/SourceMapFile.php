<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Bliptrace\Core\Concerns\HasDualKey;
use Bliptrace\Core\Enums\SourceFileKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use OwenIt\Auditing\Auditable as AuditableTrait;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * A source map or minified file uploaded for one release of a project. Frames are
 * matched by name: "~/path" matches that path on any host, a full URL only itself.
 *
 * @property int $id
 * @property string $uuid
 * @property int $project_id
 * @property string $release
 * @property string $name
 * @property SourceFileKind $kind
 * @property string|null $map_name
 * @property string $disk
 * @property string $path
 * @property int $size
 * @property string $checksum
 * @property Carbon|null $created_at
 */
class SourceMapFile extends Model implements Auditable
{
    use AuditableTrait;
    use HasDualKey;

    protected $guarded = [];

    /** @var list<string> */
    protected $auditExclude = ['path', 'disk', 'checksum'];

    protected function casts(): array
    {
        return [
            'kind' => SourceFileKind::class,
            'size' => 'integer',
        ];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** The stored bytes, or null when the blob is gone. */
    public function contents(): ?string
    {
        return Storage::disk($this->disk)->get($this->path);
    }
}
