<?php

declare(strict_types=1);

namespace Bliptrace\Core\Trackers;

/** A verified inbound change: a ticket was closed or reopened. */
final readonly class TrackerWebhook
{
    public function __construct(
        public string $deliveryId,
        public string $event,
        public string $externalId,
        public bool $closed,
    ) {}
}
