<?php

declare(strict_types=1);

namespace Bliptrace\Core\StatusPages;

use Bliptrace\Core\Enums\StatusIncidentStatus;
use Bliptrace\Core\Enums\StatusLevel;
use Bliptrace\Core\Models\MonitorDailyStat;
use Bliptrace\Core\Models\StatusIncident;
use Bliptrace\Core\Models\StatusIncidentUpdate;
use Bliptrace\Core\Models\StatusPage;
use Bliptrace\Core\Models\StatusPageComponent;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Everything a public status page shows, and nothing else: names, levels, uptime
 * and incident text. No ids, monitor URLs or tokens leave this class.
 *
 * @phpstan-type Day array{date: string, level: StatusLevel, uptime: float|null}
 * @phpstan-type Component array{name: string, level: StatusLevel, uptime: float|null, days: list<Day>}
 * @phpstan-type Update array{status: StatusIncidentStatus, message: string, at: CarbonInterface}
 * @phpstan-type IncidentView array{title: string, impact: StatusLevel, status: StatusIncidentStatus, started_at: CarbonInterface, resolved_at: CarbonInterface|null, updates: list<Update>}
 * @phpstan-type Snapshot array{name: string, intro: string|null, level: StatusLevel, components: list<Component>, active_incidents: list<IncidentView>, recent_incidents: list<IncidentView>, generated_at: CarbonInterface}
 */
final class StatusPageSnapshot
{
    public const DAYS = 90;

    public const RECENT_INCIDENT_DAYS = 14;

    /** At or above this uptime a day with failures is Degraded; below it, Outage. */
    public const DEGRADED_FLOOR = 95.0;

    /** @return Snapshot */
    public function build(StatusPage $page, int $days = self::DAYS): array
    {
        $page->loadMissing(['components.uptimeMonitor', 'components.heartbeatMonitor']);

        $today = CarbonImmutable::now('UTC')->startOfDay();
        $from = $today->subDays($days - 1);
        $stats = $this->stats($page->components, $from);

        $components = [];
        $level = StatusLevel::Unknown;

        foreach ($page->components as $component) {
            $current = $component->currentLevel();
            $level = $level->worst($current);
            $components[] = $this->component($component, $current, $stats, $from, $days);
        }

        $active = $page->incidents()->whereNull('resolved_at')->with('updates')->latest()->get();
        $recent = $page->incidents()
            ->whereNotNull('resolved_at')
            ->where('resolved_at', '>=', $today->subDays(self::RECENT_INCIDENT_DAYS))
            ->with('updates')
            ->orderByDesc('resolved_at')
            ->limit(20)
            ->get();

        foreach ($active as $incident) {
            $level = $level->worst($incident->impact);
        }

        if ($level === StatusLevel::Unknown && $components === []) {
            $level = StatusLevel::Operational;
        }

        return [
            'name' => $page->name,
            'intro' => $page->intro,
            'level' => $level,
            'components' => $components,
            'active_incidents' => $active->map($this->incident(...))->values()->all(),
            'recent_incidents' => $recent->map($this->incident(...))->values()->all(),
            'generated_at' => CarbonImmutable::now(),
        ];
    }

    /** The level of one day from its check counts. */
    public static function dayLevel(int $checks, int $failures): StatusLevel
    {
        if ($checks === 0) {
            return StatusLevel::Unknown;
        }

        if ($failures === 0) {
            return StatusLevel::Operational;
        }

        return self::percent($checks, $failures) >= self::DEGRADED_FLOOR ? StatusLevel::Degraded : StatusLevel::Outage;
    }

    private static function percent(int $checks, int $failures): float
    {
        return round(100 * ($checks - $failures) / $checks, 2);
    }

    /**
     * @param  Collection<int, StatusPageComponent>  $components
     * @return array{uptime: array<int, array<string, MonitorDailyStat>>, heartbeat: array<int, array<string, MonitorDailyStat>>}
     */
    private function stats(Collection $components, CarbonImmutable $from): array
    {
        $uptimeIds = $components->pluck('uptime_monitor_id')->filter()->values()->all();
        $heartbeatIds = $components->pluck('heartbeat_monitor_id')->filter()->values()->all();
        $out = ['uptime' => [], 'heartbeat' => []];

        if ($uptimeIds === [] && $heartbeatIds === []) {
            return $out;
        }

        MonitorDailyStat::query()
            ->where('day', '>=', $from->toDateString())
            ->where(function ($q) use ($uptimeIds, $heartbeatIds): void {
                $q->whereIn('uptime_monitor_id', $uptimeIds)->orWhereIn('heartbeat_monitor_id', $heartbeatIds);
            })
            ->get()
            ->each(function (MonitorDailyStat $stat) use (&$out): void {
                $day = $stat->day->toDateString();
                if ($stat->uptime_monitor_id !== null) {
                    $out['uptime'][$stat->uptime_monitor_id][$day] = $stat;
                } elseif ($stat->heartbeat_monitor_id !== null) {
                    $out['heartbeat'][$stat->heartbeat_monitor_id][$day] = $stat;
                }
            });

        return $out;
    }

    /**
     * @param  array{uptime: array<int, array<string, MonitorDailyStat>>, heartbeat: array<int, array<string, MonitorDailyStat>>}  $stats
     * @return Component
     */
    private function component(StatusPageComponent $component, StatusLevel $current, array $stats, CarbonImmutable $from, int $days): array
    {
        $byDay = $component->uptime_monitor_id !== null
            ? ($stats['uptime'][$component->uptime_monitor_id] ?? [])
            : ($stats['heartbeat'][(int) $component->heartbeat_monitor_id] ?? []);

        $bars = [];
        $checks = 0;
        $failures = 0;

        for ($i = 0; $i < $days; $i++) {
            $date = $from->addDays($i)->toDateString();
            $stat = $byDay[$date] ?? null;
            $c = $stat->checks ?? 0;
            $f = $stat->failures ?? 0;
            $checks += $c;
            $failures += $f;

            $bars[] = [
                'date' => $date,
                'level' => self::dayLevel($c, $f),
                'uptime' => $c > 0 ? self::percent($c, $f) : null,
            ];
        }

        return [
            'name' => $component->name,
            'level' => $current,
            'uptime' => $checks > 0 ? self::percent($checks, $failures) : null,
            'days' => $bars,
        ];
    }

    /** @return IncidentView */
    private function incident(StatusIncident $incident): array
    {
        return [
            'title' => $incident->title,
            'impact' => $incident->impact,
            'status' => $incident->status,
            'started_at' => $incident->created_at,
            'resolved_at' => $incident->resolved_at,
            'updates' => $incident->updates->map(fn (StatusIncidentUpdate $update): array => [
                'status' => $update->status,
                'message' => $update->message,
                'at' => $update->created_at,
            ])->values()->all(),
        ];
    }
}
