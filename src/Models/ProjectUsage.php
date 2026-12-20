<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Monthly event counters of one project, written by the Go ingest API.
 *
 * @property int $id
 * @property int $project_id
 * @property CarbonInterface $period
 * @property int $accepted
 * @property int $dropped_quota
 * @property int $dropped_spike
 * @property int $ignored
 */
class ProjectUsage extends Model
{
    public const CREATED_AT = null;

    protected $table = 'project_usage';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'period' => 'date',
            'accepted' => 'integer',
            'dropped_quota' => 'integer',
            'dropped_spike' => 'integer',
            'ignored' => 'integer',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
