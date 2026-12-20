<?php

declare(strict_types=1);

namespace Bliptrace\Core\Console;

use Bliptrace\Core\Actions\CheckQuotaThresholds;
use Illuminate\Console\Command;

class CheckQuotasCommand extends Command
{
    protected $signature = 'bliptrace:quotas:check';

    protected $description = 'Sync each account\'s effective event quota for the ingest API and warn accounts nearing it';

    public function handle(CheckQuotaThresholds $check): int
    {
        $this->info(sprintf('Sent %d quota warning(s).', $check()));

        return self::SUCCESS;
    }
}
