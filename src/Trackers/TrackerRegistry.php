<?php

declare(strict_types=1);

namespace Bliptrace\Core\Trackers;

use Bliptrace\Core\Contracts\IssueTrackerProvider;
use Bliptrace\Core\Enums\TrackerProvider;

/** Resolves the driver for each tracker provider. Tests swap in ArrayIssueTracker. */
class TrackerRegistry
{
    /** @param  array<string,IssueTrackerProvider>  $drivers  keyed by TrackerProvider value */
    public function __construct(private readonly array $drivers) {}

    public function for(TrackerProvider $provider): IssueTrackerProvider
    {
        return $this->drivers[$provider->value]
            ?? throw new TrackerException("No driver for {$provider->label()}.");
    }
}
