<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Models\Incident;
use Bliptrace\Core\Models\Issue;

/** Open an incident for an issue (spec §7, P2). Idempotent per open issue. */
class OpenIncident
{
    public function __invoke(Issue $issue): Incident
    {
        return Incident::firstOrCreate(
            ['project_id' => $issue->project_id, 'issue_id' => $issue->id, 'status' => 'open'],
            ['opened_at' => now()],
        );
    }
}
