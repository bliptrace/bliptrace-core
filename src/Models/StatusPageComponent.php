<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Bliptrace\Core\Concerns\HasDualKey;
use Bliptrace\Core\Enums\HeartbeatStatus;
use Bliptrace\Core\Enums\StatusLevel;
use Bliptrace\Core\Enums\UptimeStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row on a status page, backed by exactly one uptime or heartbeat monitor of
 * the page's own project.
 *
 * @property int $id
 * @property string $uuid
 * @property int $status_page_id
 * @property string $name
 * @property int|null $uptime_monitor_id
 * @property int|null $heartbeat_monitor_id
 * @property int $sort_order
 * @property-read StatusPage $statusPage
 * @property-read UptimeMonitor|null $uptimeMonitor
 * @property-read HeartbeatMonitor|null $heartbeatMonitor
 */
class StatusPageComponent extends Model
{
    use HasDualKey;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['sort_order' => 'integer'];
    }

    /** @return BelongsTo<StatusPage, $this> */
    public function statusPage(): BelongsTo
    {
        return $this->belongsTo(StatusPage::class);
    }

    /** @return BelongsTo<UptimeMonitor, $this> */
    public function uptimeMonitor(): BelongsTo
    {
        return $this->belongsTo(UptimeMonitor::class);
    }

    /** @return BelongsTo<HeartbeatMonitor, $this> */
    public function heartbeatMonitor(): BelongsTo
    {
        return $this->belongsTo(HeartbeatMonitor::class);
    }

    /** 'uptime' or 'heartbeat'. */
    public function kind(): string
    {
        return $this->uptime_monitor_id !== null ? 'uptime' : 'heartbeat';
    }

    /** The component's level right now, from its monitor's live state. */
    public function currentLevel(): StatusLevel
    {
        if ($this->uptimeMonitor !== null) {
            return match ($this->uptimeMonitor->status) {
                UptimeStatus::Up => $this->uptimeMonitor->consecutive_failures > 0 ? StatusLevel::Degraded : StatusLevel::Operational,
                UptimeStatus::Down => StatusLevel::Outage,
                UptimeStatus::New, UptimeStatus::Paused => StatusLevel::Unknown,
            };
        }

        if ($this->heartbeatMonitor !== null) {
            return match ($this->heartbeatMonitor->status) {
                HeartbeatStatus::Up => StatusLevel::Operational,
                HeartbeatStatus::Down => StatusLevel::Outage,
                HeartbeatStatus::New, HeartbeatStatus::Paused => StatusLevel::Unknown,
            };
        }

        return StatusLevel::Unknown;
    }
}
