<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Bliptrace\Core\Concerns\HasDualKey;
use Bliptrace\Core\Enums\StatusIncidentStatus;
use Bliptrace\Core\Enums\StatusLevel;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An incident posted on a status page by a person. Separate from Incident, which
 * tracks MTTR of issues.
 *
 * @property int $id
 * @property string $uuid
 * @property int $status_page_id
 * @property string $title
 * @property StatusLevel $impact
 * @property StatusIncidentStatus $status
 * @property CarbonInterface|null $resolved_at
 * @property CarbonInterface $created_at
 */
class StatusIncident extends Model
{
    use HasDualKey;

    public const MAX_TITLE = 160;

    public const MAX_MESSAGE = 5000;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'impact' => StatusLevel::class,
            'status' => StatusIncidentStatus::class,
            'resolved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<StatusPage, $this> */
    public function statusPage(): BelongsTo
    {
        return $this->belongsTo(StatusPage::class);
    }

    /** @return HasMany<StatusIncidentUpdate, $this> newest first */
    public function updates(): HasMany
    {
        return $this->hasMany(StatusIncidentUpdate::class)->orderByDesc('created_at')->orderByDesc('id');
    }

    public function isResolved(): bool
    {
        return $this->resolved_at !== null;
    }
}
