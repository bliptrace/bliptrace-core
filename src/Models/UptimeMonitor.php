<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Bliptrace\Core\Concerns\HasDualKey;
use Bliptrace\Core\Enums\UptimeStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An HTTP uptime check: Bliptrace requests the URL every interval and the monitor goes
 * Down after `failure_threshold` failed checks in a row. Alerts go to the project's
 * alert rules. The URL is checked against UrlGuard on save and again on every check.
 *
 * @property int $id
 * @property string $uuid
 * @property int $project_id
 * @property string $name
 * @property string $url
 * @property string $method
 * @property int|null $expected_status
 * @property int $interval_minutes
 * @property int $timeout_seconds
 * @property int $failure_threshold
 * @property UptimeStatus $status
 * @property int $consecutive_failures
 * @property CarbonInterface|null $last_checked_at
 * @property CarbonInterface|null $next_check_at
 * @property int|null $last_status_code
 * @property int|null $last_response_ms
 * @property string|null $last_error
 * @property CarbonInterface|null $down_since
 */
class UptimeMonitor extends Model
{
    use HasDualKey;

    public const METHODS = ['GET', 'HEAD'];

    public const MAX_INTERVAL = 1440; // one day

    public const MAX_TIMEOUT = 30;

    public const MAX_THRESHOLD = 10;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => UptimeStatus::class,
            'expected_status' => 'integer',
            'interval_minutes' => 'integer',
            'timeout_seconds' => 'integer',
            'failure_threshold' => 'integer',
            'consecutive_failures' => 'integer',
            'last_status_code' => 'integer',
            'last_response_ms' => 'integer',
            'last_checked_at' => 'datetime',
            'next_check_at' => 'datetime',
            'down_since' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $monitor): void {
            $monitor->status ??= UptimeStatus::New;
            $monitor->next_check_at ??= now();
        });
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** Whether an HTTP status counts as healthy for this monitor. */
    public function accepts(int $status): bool
    {
        return $this->expected_status === null
            ? $status >= 200 && $status < 400
            : $status === $this->expected_status;
    }
}
