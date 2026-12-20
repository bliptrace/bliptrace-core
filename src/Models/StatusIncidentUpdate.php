<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Bliptrace\Core\Concerns\HasDualKey;
use Bliptrace\Core\Enums\StatusIncidentStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $uuid
 * @property int $status_incident_id
 * @property StatusIncidentStatus $status
 * @property string $message
 * @property CarbonInterface $created_at
 */
class StatusIncidentUpdate extends Model
{
    use HasDualKey;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['status' => StatusIncidentStatus::class];
    }

    /** @return BelongsTo<StatusIncident, $this> */
    public function incident(): BelongsTo
    {
        return $this->belongsTo(StatusIncident::class, 'status_incident_id');
    }
}
