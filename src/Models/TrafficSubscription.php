<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Bliptrace\Core\Concerns\HasDualKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Auditable as AuditableTrait;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * Traffic monitoring for one application (ADR-003).
 *
 * @property int $id
 * @property string $uuid
 * @property int $account_id
 * @property int|null $ingest_key_id
 * @property string|null $interval
 * @property string|null $stripe_subscription_id
 * @property Carbon|null $paused_at
 * @property Carbon|null $cancels_at
 * @property Carbon|null $ended_at
 */
class TrafficSubscription extends Model implements Auditable
{
    use AuditableTrait;
    use HasDualKey;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['paused_at' => 'datetime', 'cancels_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function ingestKey(): BelongsTo
    {
        return $this->belongsTo(IngestKey::class);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('ended_at');
    }
}
