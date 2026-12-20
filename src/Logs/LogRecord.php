<?php

declare(strict_types=1);

namespace Bliptrace\Core\Logs;

use Carbon\CarbonImmutable;

/** One stored log record, as the dashboard reads it. */
final readonly class LogRecord
{
    /** @param  array<string, mixed>  $attributes */
    public function __construct(
        public string $uuid,
        public int $projectId,
        public CarbonImmutable $loggedAt,
        public string $level,
        public string $message,
        public string $logger,
        public array $attributes,
        public string $traceId,
        public string $requestId,
        public string $release,
        public string $environment,
    ) {}

    public static function fromRow(object $row): self
    {
        $attributes = is_string($row->attributes) ? json_decode($row->attributes, true) : (array) $row->attributes;

        return new self(
            uuid: (string) $row->uuid,
            projectId: (int) $row->project_id,
            loggedAt: CarbonImmutable::parse((string) $row->logged_at)->utc(),
            level: (string) $row->level,
            message: (string) $row->message,
            logger: (string) $row->logger,
            attributes: is_array($attributes) ? $attributes : [],
            traceId: (string) $row->trace_id,
            requestId: (string) $row->request_id,
            release: (string) $row->release,
            environment: (string) $row->environment,
        );
    }
}
