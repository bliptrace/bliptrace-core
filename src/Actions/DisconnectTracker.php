<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Models\TrackerConnection;

/** Remove a tracker connection with its links and ledger. Tickets in the tracker are left alone. */
class DisconnectTracker
{
    public function __invoke(TrackerConnection $connection): void
    {
        $connection->delete();
    }
}
