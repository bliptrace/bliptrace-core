<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Illuminate\Support\Facades\DB;

/**
 * Deletes the traffic of applications whose add-on ended more than KEEP_DAYS ago
 * (ADR-003). Removing the series removes every name and makes the totals unreachable;
 * the bare numbers left behind go with the tables' own retention.
 */
class PurgeEndedTraffic
{
    public const KEEP_DAYS = 30;

    public function __invoke(): int
    {
        return DB::table('traffic_series as s')
            ->whereNotExists(fn ($q) => $q->from('traffic_subscriptions as t')
                ->whereColumn('t.ingest_key_id', 's.ingest_key_id')
                ->where(fn ($w) => $w->whereNull('t.ended_at')->orWhere('t.ended_at', '>', now()->subDays(self::KEEP_DAYS))))
            ->delete();
    }
}
