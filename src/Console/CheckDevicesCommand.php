<?php

declare(strict_types=1);

namespace Bliptrace\Core\Console;

use Bliptrace\Core\Actions\CheckDevices;
use Illuminate\Console\Command;

class CheckDevicesCommand extends Command
{
    protected $signature = 'bliptrace:devices:check';

    protected $description = 'Update the status of devices that went silent or came back, and alert';

    public function handle(CheckDevices $check): int
    {
        $this->info(sprintf('%d device(s) changed status.', $check()));

        return self::SUCCESS;
    }
}
