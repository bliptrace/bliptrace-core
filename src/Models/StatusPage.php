<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Bliptrace\Core\Concerns\HasDualKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A public status page for a project, reachable at /status/{slug} once public.
 *
 * @property int $id
 * @property string $uuid
 * @property int $project_id
 * @property string $name
 * @property string $slug
 * @property bool $is_public
 * @property string|null $intro
 */
class StatusPage extends Model
{
    use HasDualKey;

    public const MAX_NAME = 120;

    public const MAX_INTRO = 2000;

    public const MAX_COMPONENTS = 50;

    /** Slugs that would read as Bliptrace's own pages. */
    public const RESERVED_SLUGS = ['admin', 'api', 'app', 'bliptrace', 'status', 'www', 'login', 'help', 'support'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_public' => 'boolean'];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return HasMany<StatusPageComponent, $this> */
    public function components(): HasMany
    {
        return $this->hasMany(StatusPageComponent::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<StatusIncident, $this> */
    public function incidents(): HasMany
    {
        return $this->hasMany(StatusIncident::class);
    }
}
