<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Checks and failures of one monitor on one UTC day. Internal only: it has no uuid
 * and is never exposed; status pages read it through StatusPageSnapshot.
 *
 * @property int $id
 * @property int|null $uptime_monitor_id
 * @property int|null $heartbeat_monitor_id
 * @property CarbonInterface $day
 * @property int $checks
 * @property int $failures
 */
class MonitorDailyStat extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'day' => 'date',
            'checks' => 'integer',
            'failures' => 'integer',
        ];
    }
}
