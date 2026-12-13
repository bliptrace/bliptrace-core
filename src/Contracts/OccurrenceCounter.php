<?php

declare(strict_types=1);

namespace Bliptrace\Core\Contracts;

use DateTimeInterface;

/**
 * Counts an issue's occurrences inside a time window — what a spike alert measures.
 * Kept apart from OccurrenceStore so adding it does not break existing store
 * implementations (hosts and tests that bind their own OccurrenceStore).
 */
interface OccurrenceCounter
{
    public function countSince(string $issueUuid, DateTimeInterface $since): int;
}
