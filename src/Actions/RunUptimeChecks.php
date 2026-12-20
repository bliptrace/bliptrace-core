<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Alerting\UptimeAlerter;
use Bliptrace\Core\Enums\UptimeStatus;
use Bliptrace\Core\Exceptions\UnsafeUrlException;
use Bliptrace\Core\Models\UptimeMonitor;
use Bliptrace\Core\StatusPages\MonitorHistory;
use Bliptrace\Core\Uptime\UrlGuard;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Check every due, unpaused monitor once. A monitor goes Down after
 * `failure_threshold` failures in a row and alerts once; it alerts again only when
 * a later check succeeds (recovered). The URL is re-checked by UrlGuard before
 * each request and the request is pinned to that address and never follows
 * redirects, so it cannot be steered at an internal service.
 */
class RunUptimeChecks
{
    public function __construct(
        private readonly UrlGuard $guard,
        private readonly UptimeAlerter $alerter,
        private readonly MonitorHistory $history,
    ) {}

    /** @return array{checked: int, down: int, recovered: int} */
    public function __invoke(): array
    {
        $totals = ['checked' => 0, 'down' => 0, 'recovered' => 0];

        UptimeMonitor::query()
            ->where('status', '!=', UptimeStatus::Paused->value)
            ->where(fn ($q) => $q->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()))
            ->orderBy('id')
            ->chunkById(200, function ($monitors) use (&$totals): void {
                foreach ($monitors as $monitor) {
                    $event = $this->check($monitor);
                    $totals['checked']++;

                    if ($event === UptimeAlerter::DOWN) {
                        $totals['down']++;
                    } elseif ($event === UptimeAlerter::RECOVERED) {
                        $totals['recovered']++;
                    }
                }
            });

        return $totals;
    }

    /** Run one check and return the alert event it caused, if any. */
    public function check(UptimeMonitor $monitor): ?string
    {
        [$code, $ms, $error] = $this->probe($monitor);

        $healthy = $error === null && $code !== null && $monitor->accepts($code);

        $monitor->forceFill([
            'last_checked_at' => now(),
            'next_check_at' => now()->addMinutes($monitor->interval_minutes),
            'last_status_code' => $code,
            'last_response_ms' => $ms,
            'last_error' => $healthy ? null : ($error ?? 'Unexpected HTTP status '.$code),
        ]);

        $event = null;

        if ($healthy) {
            if ($monitor->status === UptimeStatus::Down) {
                $event = UptimeAlerter::RECOVERED;
            }
            $monitor->forceFill(['status' => UptimeStatus::Up, 'consecutive_failures' => 0, 'down_since' => null]);
        } else {
            $monitor->consecutive_failures++;

            if ($monitor->status !== UptimeStatus::Down && $monitor->consecutive_failures >= $monitor->failure_threshold) {
                $monitor->forceFill(['status' => UptimeStatus::Down, 'down_since' => now()]);
                $event = UptimeAlerter::DOWN;
            }
        }

        $monitor->save();
        $this->history->record($monitor, ! $healthy);

        if ($event !== null) {
            $this->alerter->send($monitor, $event);
        }

        return $event;
    }

    /** @return array{0: int|null, 1: int|null, 2: string|null} status code, response ms, error */
    private function probe(UptimeMonitor $monitor): array
    {
        try {
            $target = $this->guard->check($monitor->url);
        } catch (UnsafeUrlException $e) {
            return [null, null, 'Refused: '.$e->getMessage()];
        }

        $started = hrtime(true);

        try {
            $response = Http::timeout($monitor->timeout_seconds)
                ->connectTimeout(min($monitor->timeout_seconds, 10))
                ->withoutRedirecting()
                ->withHeaders(['User-Agent' => 'Bliptrace-Uptime/1.0'])
                ->withOptions(['curl' => [CURLOPT_RESOLVE => [$target->curlResolve()]]])
                ->send($monitor->method, $target->url);

            return [$response->status(), $this->elapsed($started), null];
        } catch (Throwable $e) {
            return [null, $this->elapsed($started), Str::limit($e->getMessage(), 480)];
        }
    }

    private function elapsed(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
