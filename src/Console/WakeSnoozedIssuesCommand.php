<?php

declare(strict_types=1);

namespace Bliptrace\Core\Console;

use Bliptrace\Core\Actions\WakeSnoozedIssues;
use Illuminate\Console\Command;

class WakeSnoozedIssuesCommand extends Command
{
    protected $signature = 'bliptrace:issues:wake';

    protected $description = 'Reopen snoozed issues whose snooze time or occurrence threshold has been reached';

    public function handle(WakeSnoozedIssues $wake): int
    {
        $this->info(sprintf('Reopened %d snoozed issue(s).', $wake()));

        return self::SUCCESS;
    }
}
