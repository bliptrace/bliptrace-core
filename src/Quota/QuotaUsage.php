<?php

declare(strict_types=1);

namespace Bliptrace\Core\Quota;

use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\AccountQuota;
use Bliptrace\Core\Models\Project;
use Bliptrace\Core\Models\ProjectUsage;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** Reads the monthly counters the ingest API writes to project_usage. */
final class QuotaUsage
{
    /** The first day (UTC) of the month containing $at. */
    public static function period(?CarbonInterface $at = null): CarbonImmutable
    {
        return CarbonImmutable::parse($at ?? now())->utc()->startOfMonth();
    }

    public function forAccount(Account $account, ?CarbonInterface $at = null): AccountUsage
    {
        $period = self::period($at);
        /** @var AccountQuota|null $quota */
        $quota = $account->quota()->first();

        $totals = ProjectUsage::query()
            ->whereIn('project_id', Project::withTrashed()->where('account_id', $account->id)->select('id'))
            ->where('period', $period->toDateString())
            ->selectRaw('COALESCE(SUM(accepted), 0) AS accepted, COALESCE(SUM(dropped_quota), 0) AS dropped_quota, COALESCE(SUM(dropped_spike), 0) AS dropped_spike, COALESCE(SUM(ignored), 0) AS ignored')
            ->toBase()
            ->first();

        return new AccountUsage(
            period: $period,
            enforced: (bool) $quota?->enforced,
            limit: $quota?->monthly_event_limit,
            accepted: (int) ($totals->accepted ?? 0),
            droppedQuota: (int) ($totals->dropped_quota ?? 0),
            droppedSpike: (int) ($totals->dropped_spike ?? 0),
            ignored: (int) ($totals->ignored ?? 0),
        );
    }

    /**
     * Each of the last $months months for one project, newest first, months without
     * traffic included as zeros.
     *
     * @return Collection<int, array{period: CarbonImmutable, accepted: int, dropped_quota: int, dropped_spike: int, ignored: int}>
     */
    public function history(Project $project, int $months = 6): Collection
    {
        $current = self::period();
        $from = $current->subMonthsNoOverflow(max(1, $months) - 1);

        $rows = ProjectUsage::query()
            ->where('project_id', $project->id)
            ->where('period', '>=', $from->toDateString())
            ->get()
            ->keyBy(fn (ProjectUsage $row): string => $row->period->format('Y-m'));

        return collect(range(0, max(1, $months) - 1))->map(function (int $i) use ($current, $rows): array {
            $period = $current->subMonthsNoOverflow($i);
            /** @var ProjectUsage|null $row */
            $row = $rows->get($period->format('Y-m'));

            return [
                'period' => $period,
                'accepted' => $row->accepted ?? 0,
                'dropped_quota' => $row->dropped_quota ?? 0,
                'dropped_spike' => $row->dropped_spike ?? 0,
                'ignored' => $row->ignored ?? 0,
            ];
        });
    }
}
