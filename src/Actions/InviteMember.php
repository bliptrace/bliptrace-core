<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Contracts\EntitlementGate;
use Bliptrace\Core\Enums\ProjectRole;
use Bliptrace\Core\Exceptions\SeatLimitException;
use Bliptrace\Core\Models\Membership;
use Bliptrace\Core\Models\Project;

/**
 * Invite a user to a project (spec §6, §18). A brand-new user (not yet a member of
 * any project in the account) consumes a seat; reject when none remain.
 */
class InviteMember
{
    public function __construct(private readonly EntitlementGate $gate) {}

    public function __invoke(Project $project, int $userId, ProjectRole $role = ProjectRole::Member): Membership
    {
        $accountProjectIds = Project::where('account_id', $project->account_id)->pluck('id');
        $isNewToAccount = ! Membership::whereIn('project_id', $accountProjectIds)
            ->where('user_id', $userId)
            ->exists();

        if ($isNewToAccount && $this->gate->seatsRemaining($project->account_id) <= 0) {
            throw new SeatLimitException('No seats remaining; add a seat to invite more members.');
        }

        return Membership::firstOrCreate(
            ['project_id' => $project->id, 'user_id' => $userId],
            ['role' => $role->value],
        );
    }
}
