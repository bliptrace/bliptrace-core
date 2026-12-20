<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Bliptrace\Core\Concerns\HasDualKey;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $uuid
 * @property int $project_id
 * @property int $issue_id
 * @property int $tracker_connection_id
 * @property string $external_id
 * @property string $external_url
 * @property string $external_state
 * @property CarbonInterface|null $synced_at
 * @property-read Issue $issue
 * @property-read TrackerConnection $connection
 */
class TrackerLink extends Model
{
    use HasDualKey;

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['synced_at' => 'datetime'];
    }

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(TrackerConnection::class, 'tracker_connection_id');
    }

    public function isClosed(): bool
    {
        return $this->external_state === self::CLOSED;
    }
}
