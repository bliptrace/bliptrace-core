<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An account's effective quota as the Go ingest API reads it. Written only by
 * SyncAccountQuota; never edit it by hand (edit the entitlement override instead).
 *
 * @property int $id
 * @property int $account_id
 * @property bool $enforced
 * @property int|null $monthly_event_limit
 * @property int|null $spike_per_minute
 * @property CarbonInterface|null $warned_period
 * @property int|null $warned_percent
 */
class AccountQuota extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'enforced' => 'boolean',
            'monthly_event_limit' => 'integer',
            'spike_per_minute' => 'integer',
            'warned_period' => 'date',
            'warned_percent' => 'integer',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
