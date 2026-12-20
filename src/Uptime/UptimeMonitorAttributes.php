<?php

declare(strict_types=1);

namespace Bliptrace\Core\Uptime;

use Bliptrace\Core\Models\UptimeMonitor;
use InvalidArgumentException;

/**
 * Validates and normalises the editable fields of an uptime monitor. Shared by
 * CreateUptimeMonitor and UpdateUptimeMonitor.
 */
final class UptimeMonitorAttributes
{
    public const MAX_NAME = 120;

    public function __construct(private readonly UrlGuard $guard) {}

    /**
     * @param  array{name: string, url: string, method?: string, expected_status?: int|null, interval_minutes: int, timeout_seconds?: int, failure_threshold?: int}  $attributes
     * @return array{name: string, url: string, method: string, expected_status: int|null, interval_minutes: int, timeout_seconds: int, failure_threshold: int}
     *
     * @throws InvalidArgumentException (UnsafeUrlException for a refused URL)
     */
    public function validate(array $attributes): array
    {
        $name = trim($attributes['name']);
        $method = strtoupper(trim($attributes['method'] ?? 'GET'));
        $expected = $attributes['expected_status'] ?? null;
        $interval = (int) $attributes['interval_minutes'];
        $timeout = (int) ($attributes['timeout_seconds'] ?? 10);
        $threshold = (int) ($attributes['failure_threshold'] ?? 2);

        if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
            throw new InvalidArgumentException('A monitor needs a name of 1 to '.self::MAX_NAME.' characters.');
        }

        if (! in_array($method, UptimeMonitor::METHODS, true)) {
            throw new InvalidArgumentException('The method must be GET or HEAD.');
        }

        if ($expected !== null && ((int) $expected < 100 || (int) $expected > 599)) {
            throw new InvalidArgumentException('The expected status must be an HTTP status from 100 to 599.');
        }

        if ($interval < 1 || $interval > UptimeMonitor::MAX_INTERVAL) {
            throw new InvalidArgumentException('The interval must be between 1 minute and one day.');
        }

        if ($timeout < 1 || $timeout > UptimeMonitor::MAX_TIMEOUT) {
            throw new InvalidArgumentException('The timeout must be between 1 and '.UptimeMonitor::MAX_TIMEOUT.' seconds.');
        }

        if ($threshold < 1 || $threshold > UptimeMonitor::MAX_THRESHOLD) {
            throw new InvalidArgumentException('The failure threshold must be between 1 and '.UptimeMonitor::MAX_THRESHOLD.'.');
        }

        $url = $this->guard->check($attributes['url'])->url;

        return [
            'name' => $name,
            'url' => $url,
            'method' => $method,
            'expected_status' => $expected === null ? null : (int) $expected,
            'interval_minutes' => $interval,
            'timeout_seconds' => $timeout,
            'failure_threshold' => $threshold,
        ];
    }
}
