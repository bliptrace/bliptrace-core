<?php

declare(strict_types=1);

it('registers and merges config', function (): void {
    expect(config('bliptrace'))->toBeArray()
        ->and(config('bliptrace.retention_days'))->toBe(14)
        ->and(config('bliptrace.drivers'))->toHaveKeys([
            'fingerprinter', 'scrubber', 'issue_store', 'occurrence_store',
            'endpoint_resolver', 'entitlement_gate', 'support_provider',
            'report_generator', 'notifier',
        ]);
});
