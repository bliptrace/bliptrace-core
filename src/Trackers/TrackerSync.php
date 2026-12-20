<?php

declare(strict_types=1);

namespace Bliptrace\Core\Trackers;

/**
 * Loop guard. While an inbound webhook applies a tracker change to an issue, the
 * issue observer must not push that same change back out (GitHub closes → issue
 * resolves → would close GitHub again → webhook …). State convergence (each side
 * skips a change it already has) stops the loop too; this keeps it from even
 * queueing the redundant job.
 */
final class TrackerSync
{
    private static int $inbound = 0;

    /**
     * @template T
     *
     * @param  callable():T  $callback
     * @return T
     */
    public static function inbound(callable $callback): mixed
    {
        self::$inbound++;
        try {
            return $callback();
        } finally {
            self::$inbound--;
        }
    }

    public static function applyingInbound(): bool
    {
        return self::$inbound > 0;
    }
}
