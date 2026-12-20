<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Bliptrace\Core\Concerns\HasDualKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A deploy marker: a release shipped to an environment at a point in time.
 *
 * @property int $id
 * @property string $uuid
 * @property int $project_id
 * @property string $release
 * @property string|null $environment
 * @property string|null $commit_sha
 * @property string|null $url
 * @property Carbon $deployed_at
 */
class Deploy extends Model
{
    use HasDualKey;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['deployed_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
