<?php

declare(strict_types=1);

namespace Bliptrace\Core\Console;

use Bliptrace\Core\Actions\RunUptimeChecks;
use Illuminate\Console\Command;

class RunUptimeChecksCommand extends Command
{
    protected $signature = 'bliptrace:uptime:check';

    protected $description = 'Run due HTTP uptime checks and alert on down and recovered monitors';

    public function handle(RunUptimeChecks $run): int
    {
        $totals = $run();

        $this->info(sprintf('%d checked, %d went down, %d recovered.', $totals['checked'], $totals['down'], $totals['recovered']));

        return self::SUCCESS;
    }
}
