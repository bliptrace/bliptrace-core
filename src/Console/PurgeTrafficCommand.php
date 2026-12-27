<?php

declare(strict_types=1);

namespace Bliptrace\Core\Console;

use Bliptrace\Core\Actions\PurgeEndedTraffic;
use Illuminate\Console\Command;

class PurgeTrafficCommand extends Command
{
    protected $signature = 'bliptrace:traffic:purge';

    protected $description = 'Delete the traffic of applications whose add-on ended more than 30 days ago';

    public function handle(PurgeEndedTraffic $purge): int
    {
        $this->info("Deleted {$purge()} traffic series.");

        return self::SUCCESS;
    }
}
