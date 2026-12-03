<?php

declare(strict_types=1);

// Config reads the BLIPTRACE_* env names (the G8SCOPE_* fallback was removed in 0.4.0).

function loadConfigWithEnv(array $env): array
{
    foreach ($env as $key => $value) {
        putenv("{$key}={$value}");
        $_ENV[$key] = $_SERVER[$key] = $value;
    }

    try {
        return require __DIR__.'/../../config/bliptrace.php';
    } finally {
        foreach (array_keys($env) as $key) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }
    }
}

it('reads the BLIPTRACE_* env names', function (): void {
    $config = loadConfigWithEnv([
        'BLIPTRACE_API_URL' => 'https://new.example.test',
        'BLIPTRACE_OCCURRENCES_RETENTION_DAYS' => '30',
        'BLIPTRACE_BILLING_DRIVER' => 'stripe',
    ]);

    expect($config['endpoints']['api'])->toBe('https://new.example.test')
        ->and($config['occurrences']['retention_days'])->toBe(30)
        ->and($config['drivers']['billing_provider'])->toContain('Stripe');
});

it('ignores the removed G8SCOPE_* names', function (): void {
    $config = loadConfigWithEnv(['G8SCOPE_API_URL' => 'https://old.example.test']);

    expect($config['endpoints']['api'])->not->toBe('https://old.example.test');
});
