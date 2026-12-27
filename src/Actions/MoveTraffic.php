<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Models\IngestKey;
use Bliptrace\Core\Models\TrafficSubscription;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Moves the traffic add-on, and its history, to a replacement key of the same project,
 * so replacing a key never means paying again.
 */
class MoveTraffic
{
    public function __invoke(IngestKey $from, IngestKey $to): void
    {
        if ($from->project_id !== $to->project_id || ! $to->isActive() || $to->monitorsTraffic()) {
            throw new InvalidArgumentException('Choose an active key of the same project that is not monitored yet.');
        }

        DB::transaction(function () use ($from, $to): void {
            TrafficSubscription::active()->where('ingest_key_id', $from->id)->update(['ingest_key_id' => $to->id]);

            // A series the new key already has (it was monitored before) cannot be merged.
            $has = DB::table('traffic_series')->where('ingest_key_id', $to->id)->exists();
            if (! $has) {
                DB::table('traffic_series')->where('ingest_key_id', $from->id)->update(['ingest_key_id' => $to->id]);
            }
        });
    }
}
