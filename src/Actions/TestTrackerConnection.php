<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Models\TrackerConnection;
use Bliptrace\Core\Trackers\TrackerException;
use Bliptrace\Core\Trackers\TrackerRegistry;

/** Check a connection reaches its repository / project; records the outcome on it. */
class TestTrackerConnection
{
    public function __construct(private readonly TrackerRegistry $trackers) {}

    /** @throws TrackerException */
    public function __invoke(TrackerConnection $connection): void
    {
        try {
            $this->trackers->for($connection->provider)->test($connection);
        } catch (TrackerException $e) {
            $connection->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 500), 'last_error_at' => now()])->save();

            throw $e;
        }

        $connection->forceFill(['last_error' => null, 'last_error_at' => null])->save();
    }
}
