<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Bliptrace\Core\Concerns\HasDualKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $uuid
 * @property int $project_id
 * @property string|null $name
 * @property string $prefix
 * @property string $key_hash
 * @property string|null $last_four
 * @property Carbon|null $last_used_at
 * @property Carbon|null $revoked_at
 * @property-read Project $project
 */
class IngestKey extends Model
{
    use HasDualKey;

    protected $guarded = [];

    protected $hidden = ['key_hash'];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function trafficSubscriptions(): HasMany
    {
        return $this->hasMany(TrafficSubscription::class);
    }

    public function monitorsTraffic(): bool
    {
        return $this->trafficSubscriptions()->whereNull('ended_at')->exists();
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null;
    }
}
