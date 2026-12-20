<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Bliptrace\Core\Concerns\HasDualKey;
use Bliptrace\Core\Enums\HeartbeatStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A cron / scheduled-job heartbeat: the job pings its URL on every run, and the
 * monitor goes Down when no ping arrives within interval + grace (spec §14 keeps
 * central missed-cron monitoring in scope). Alerts go to the project's alert rules.
 *
 * @property int $id
 * @property string $uuid
 * @property int $project_id
 * @property string $name
 * @property string $token
 * @property int $interval_minutes
 * @property int $grace_minutes
 * @property HeartbeatStatus $status
 * @property CarbonInterface|null $last_ping_at
 * @property CarbonInterface|null $next_due_at
 * @property CarbonInterface|null $down_since
 */
class HeartbeatMonitor extends Model
{
    use HasDualKey;

    public const MAX_MINUTES = 525600; // one year

    protected $guarded = [];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return [
            'status' => HeartbeatStatus::class,
            'interval_minutes' => 'integer',
            'grace_minutes' => 'integer',
            'last_ping_at' => 'datetime',
            'next_due_at' => 'datetime',
            'down_since' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $monitor): void {
            $monitor->token ??= self::newToken();
            $monitor->status ??= HeartbeatStatus::New;
        });
    }

    public static function newToken(): string
    {
        return 'hb_'.Str::lower(Str::random(40));
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** When the monitor counts as missed: the next expected ping plus grace. */
    public function overdueAt(): ?CarbonInterface
    {
        return $this->next_due_at?->copy()->addMinutes($this->grace_minutes);
    }
}
