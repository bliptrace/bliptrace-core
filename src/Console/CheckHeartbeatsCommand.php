<?php

declare(strict_types=1);

namespace Bliptrace\Core\Console;

use Bliptrace\Core\Actions\CheckMissedHeartbeats;
use Illuminate\Console\Command;

class CheckHeartbeatsCommand extends Command
{
    protected $signature = 'bliptrace:heartbeats:check';

    protected $description = 'Mark heartbeat monitors that missed their interval and grace as down, and alert';

    public function handle(CheckMissedHeartbeats $check): int
    {
        $this->info(sprintf('%d heartbeat monitor(s) went down.', $check()));

        return self::SUCCESS;
    }
}
