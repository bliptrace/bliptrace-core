<?php

declare(strict_types=1);

namespace Bliptrace\Core\Trackers;

/** A ticket the tracker created: its id there and the browser URL. */
final readonly class TrackerTicket
{
    public function __construct(public string $externalId, public string $url) {}
}
