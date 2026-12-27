<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Models\Project;
use Illuminate\Support\Facades\DB;

/**
 * Archive (soft-delete) a project and revoke every active ingest key, so the
 * ingest API stops accepting its events at once. Issues and occurrences stay
 * until retention expires. Traffic add-ons stop renewing first: if the billing
 * provider cannot be reached, nothing is archived and nobody keeps paying unnoticed.
 */
class ArchiveProject
{
    public function __invoke(Project $project): void
    {
        app(CancelTraffic::class)(...$project->ingestKeys()->pluck('id'));

        DB::transaction(function () use ($project): void {
            $project->ingestKeys()->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $project->delete();
        });
    }
}
