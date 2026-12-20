<?php

declare(strict_types=1);

namespace Bliptrace\Core\Console;

use Bliptrace\Core\Actions\MaintainLogPartitions;
use Illuminate\Console\Command;

class MaintainLogsCommand extends Command
{
    protected $signature = 'bliptrace:logs:maintain {--dry-run : Report what would be created, dropped and deleted without changing anything}';

    protected $description = 'Create upcoming log partitions and remove log records past bliptrace.logs.retention_days';

    public function handle(MaintainLogPartitions $maintain): int
    {
        $result = $maintain(dryRun: (bool) $this->option('dry-run'));

        if ($result['dry_run']) {
            $this->warn('Dry run: nothing was changed.');
        }
        $this->info('Retention cutoff: '.$result['cutoff']);
        $this->line('Created: '.(implode(', ', $result['created']) ?: 'none'));
        $this->line('Dropped: '.(implode(', ', $result['dropped']) ?: 'none'));
        $this->line('Rows past retention deleted: '.$result['deleted']);

        return self::SUCCESS;
    }
}
