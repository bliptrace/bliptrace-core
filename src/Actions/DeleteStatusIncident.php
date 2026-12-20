<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Models\StatusIncident;

/** Delete an incident and its updates, e.g. one posted by mistake. */
class DeleteStatusIncident
{
    public function __invoke(StatusIncident $incident): void
    {
        $incident->delete();
    }
}
