<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Bliptrace\Core\Concerns\HasDualKey;
use Bliptrace\Core\Enums\DeviceStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A device that checks in (ADR-004): its latest state only.
 *
 * @property int $id
 * @property string $uuid
 * @property int $project_id
 * @property string $external_id
 * @property string $name
 * @property string $group
 * @property string $via
 * @property string $firmware
 * @property CarbonInterface|null $app_seen_at
 * @property CarbonInterface|null $app_due_at
 * @property CarbonInterface|null $device_seen_at
 * @property CarbonInterface|null $device_due_at
 * @property CarbonInterface|null $offline_at
 * @property DeviceStatus $status
 * @property CarbonInterface $status_since
 * @property float|null $battery_pct
 * @property float|null $signal_dbm
 * @property float|null $temp_c
 * @property float|null $mem_free_pct
 * @property float|null $disk_free_pct
 * @property int|null $uptime_s
 * @property string $restart_reason
 */
class Device extends Model
{
    use HasDualKey;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'app_seen_at' => 'datetime',
            'app_due_at' => 'datetime',
            'device_seen_at' => 'datetime',
            'device_due_at' => 'datetime',
            'offline_at' => 'datetime',
            'status' => DeviceStatus::class,
            'status_since' => 'datetime',
            'battery_pct' => 'float',
            'signal_dbm' => 'float',
            'temp_c' => 'float',
            'mem_free_pct' => 'float',
            'disk_free_pct' => 'float',
            'uptime_s' => 'integer',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function label(): string
    {
        return $this->name !== '' ? $this->name : $this->external_id;
    }

    public function lastSeenAt(): ?CarbonInterface
    {
        return collect([$this->app_seen_at, $this->device_seen_at])->filter()->max();
    }

    /** Status from the signals alone, without looking at the gateway. */
    public function signalStatus(CarbonInterface $now): DeviceStatus
    {
        $app = $this->app_due_at?->gte($now) ?? false;
        $device = $this->device_due_at?->gte($now) ?? false;

        return match (true) {
            $this->offline_at !== null => DeviceStatus::Offline,
            $app => DeviceStatus::Online,
            $device => $this->app_seen_at === null ? DeviceStatus::Online : DeviceStatus::AppStopped,
            default => DeviceStatus::Offline,
        };
    }

    /** How long a silence is tolerated: due minus seen, the longer of the two signals. */
    public function toleranceSeconds(): int
    {
        return (int) max(
            $this->app_seen_at?->diffInSeconds($this->app_due_at) ?? 0,
            $this->device_seen_at?->diffInSeconds($this->device_due_at) ?? 0,
        );
    }
}
