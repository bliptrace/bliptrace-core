<?php

declare(strict_types=1);
use Bliptrace\Core\Billing\StripeBillingProvider;

/*
 * bliptrace-core configuration.
 *
 * Driver-based seams: each contract resolves to a concrete implementation. The
 * web app binds production drivers; tests bind array/stub drivers. See spec §18.
 */
return [
    'drivers' => [
        'fingerprinter' => null,   // implements Bliptrace\Core\Contracts\Fingerprinter
        'scrubber' => null,        // implements Bliptrace\Core\Contracts\Scrubber
        'issue_store' => null,     // implements Bliptrace\Core\Contracts\IssueStore (Postgres)
        'occurrence_store' => null, // implements Bliptrace\Core\Contracts\OccurrenceStore (Postgres)
        'endpoint_resolver' => null,
        'entitlement_gate' => null,
        // BillingProvider: 'stripe' selects the Stripe Checkout driver (ADR-002);
        // anything else (or unset) falls back to ManualBillingProvider (admin unlock).
        'billing_provider' => env('BLIPTRACE_BILLING_DRIVER') === 'stripe'
            ? StripeBillingProvider::class
            : null,
        'apm_store' => null,        // implements Bliptrace\Core\Contracts\ApmStore
        'metric_store' => null,     // implements Bliptrace\Core\Contracts\MetricStore
        'rum_store' => null,        // implements Bliptrace\Core\Contracts\RumStore
        'tenant_connection_resolver' => null, // implements Bliptrace\Core\Contracts\TenantConnectionResolver
        'support_provider' => null,
        'report_generator' => null,
        'notifier' => null,
        'host_resolver' => null,
        'issue_explainer' => null,  // implements Bliptrace\Core\Contracts\IssueExplainer (default: Anthropic)
        'tracker_registry' => null, // Bliptrace\Core\Trackers\TrackerRegistry (GitHub, Jira and Linear drivers)   // implements Bliptrace\Core\Uptime\HostResolver (uptime SSRF guard)
    ],

    // Default retention in days for the shared tier (illustrative — set during pricing).
    'retention_days' => 14,

    // Free seats granted to a new account (owner is always free on top of this).
    // The web app overrides this from a DB setting so admins can change the default.
    'default_free_seats' => (int) env('BLIPTRACE_DEFAULT_FREE_SEATS', 3),

    // Default (shared) endpoints provisioned for every new project (Project Observer).
    'endpoints' => [
        'api' => env('BLIPTRACE_API_URL', 'https://ingest.scope.g8suite.com'),
        'mcp' => env('BLIPTRACE_MCP_URL', 'https://mcp.scope.g8suite.com'),
    ],

    // Billing (BillingProvider driver) — spec §12–13, ADR-002: Stripe is the only
    // gateway, prices in USD. Endpoint unlocks are one-time (mode=payment); seats
    // are a Stripe subscription (mode=subscription). Currency comes from the Price.
    'billing' => [
        'stripe' => [
            'secret' => env('STRIPE_SECRET'),
            'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
            // Stripe Price IDs per capability: one-time USD Prices for custom_api /
            // custom_mcp, a recurring USD Price for seats. Null/empty = manual unlock.
            'prices' => [
                'custom_api' => env('STRIPE_PRICE_CUSTOM_API'),
                'custom_mcp' => env('STRIPE_PRICE_CUSTOM_MCP'),
                'seats' => env('STRIPE_PRICE_SEAT'),
                // Traffic monitoring add-on, per application (ADR-003): recurring USD Prices.
                'traffic_month' => env('STRIPE_PRICE_TRAFFIC_MONTH'),
                'traffic_year' => env('STRIPE_PRICE_TRAFFIC_YEAR'),
            ],
        ],
        // Where Stripe returns the customer after checkout. `{CHECKOUT_SESSION_ID}`
        // in the success URL is substituted by Stripe.
        'success_url' => env('BLIPTRACE_BILLING_SUCCESS_URL'),
        'cancel_url' => env('BLIPTRACE_BILLING_CANCEL_URL'),
        // Stripe Tax (automatic_tax) on checkout. Requires Stripe Tax activated +
        // tax registrations in the Stripe account. Off by default.
        'tax_enabled' => (bool) env('BLIPTRACE_BILLING_TAX', false),
    ],

    // g8desk support integration (SupportProvider driver) — spec §15.
    'g8desk' => [
        'base_url' => env('BLIPTRACE_G8DESK_URL', ''),
        'token' => env('BLIPTRACE_G8DESK_TOKEN'),
        'organization' => env('BLIPTRACE_G8DESK_ORG'),
        'product' => env('BLIPTRACE_G8DESK_PRODUCT'),
    ],

    // AI explanations of issues ("Explain this issue"). Off unless switched on here
    // AND opted in per account by an owner, because issue context goes to a
    // third-party model provider. Only the scrubbed exception, top frames, release,
    // environment and counts are sent. The API key stays in .env.
    'ai' => [
        'enabled' => (bool) env('BLIPTRACE_AI_ENABLED', false),
        'api_key' => env('ANTHROPIC_API_KEY'),
        'model' => env('BLIPTRACE_AI_MODEL', 'claude-sonnet-5-5'),
        'effort' => env('BLIPTRACE_AI_EFFORT', 'medium'),
        // Server-side refusal fallback ("default"), or empty to send none.
        'fallbacks' => env('BLIPTRACE_AI_FALLBACKS', 'default'),
        'api_url' => env('BLIPTRACE_AI_API_URL', 'https://api.anthropic.com/v1/messages'),
        'timeout' => (int) env('BLIPTRACE_AI_TIMEOUT', 60),
        'max_frames' => 15,
        'per_account_per_hour' => (int) env('BLIPTRACE_AI_PER_ACCOUNT_PER_HOUR', 20),
    ],

    // Issue tracker sync (GitHub Issues, Jira Cloud, Linear). Credentials are per
    // project, encrypted in tracker_connections; only the API bases are configurable
    // here (GitHub Enterprise Server: https://ghe.example.com/api/v3).
    'trackers' => [
        'github_api_url' => env('BLIPTRACE_GITHUB_API_URL', 'https://api.github.com'),
        'linear_api_url' => env('BLIPTRACE_LINEAR_API_URL', 'https://api.linear.app/graphql'),
    ],

    // Occurrences live in Postgres, partitioned monthly. bliptrace:occurrences:maintain
    // (scheduled daily) drops partitions older than this; the longest entitlement
    // retention_days wins if higher. 14 = spec §13 shared-tier figure (illustrative).
    'occurrences' => [
        'retention_days' => (int) env('BLIPTRACE_OCCURRENCES_RETENTION_DAYS', 14),
    ],

    // Log records (POST /v1/logs on the ingest API), partitioned monthly like
    // occurrences. bliptrace:logs:maintain (daily) removes records older than
    // retention_days; one value for every account. max_page caps one Logs page read.
    'logs' => [
        'retention_days' => (int) env('BLIPTRACE_LOGS_RETENTION_DAYS', 14),
        'max_page' => 500,
    ],

    // Fair-use event quotas + spike protection (enforced by the Go ingest API, which
    // reads the effective values from account_quotas, kept in step by
    // bliptrace:quotas:check). Off by default: while off, nothing is limited.
    'quotas' => [
        'enabled' => (bool) env('BLIPTRACE_QUOTAS_ENABLED', false),
        // Monthly accepted events per account, by plan. An entitlement's
        // monthly_event_limit overrides these. null => unlimited.
        'monthly_events' => [
            'free' => (int) env('BLIPTRACE_QUOTA_FREE_EVENTS', 50000),
            'team' => (int) env('BLIPTRACE_QUOTA_TEAM_EVENTS', 500000),
        ],
        // Owners are warned once per month at each threshold (percent of the limit).
        'warn_at_percent' => [80, 100],
        // Per-project burst cap (events per minute, token bucket on each API node).
        // A project's spike_limit_per_minute overrides it. 0 => no cap.
        'spike_per_minute' => (int) env('BLIPTRACE_SPIKE_PER_MINUTE', 1000),
    ],

    // Custom grouping rules (per project, first match wins).
    'grouping' => [
        'max_rules' => 50,
        'max_pattern_length' => 255,
        // How many recent occurrences (last 7 days) the preview scans.
        'preview_limit' => 500,
    ],

    // JavaScript source maps, uploaded per release through the Integration API and
    // applied when a stack trace is viewed. Stored on a private disk.
    'source_maps' => [
        'disk' => env('BLIPTRACE_SOURCE_MAPS_DISK', 'local'),
        'max_bytes' => (int) env('BLIPTRACE_SOURCE_MAPS_MAX_BYTES', 40 * 1024 * 1024),
        'max_files_per_release' => 500,
        // Lines of original source shown either side of a symbolicated frame.
        'context_lines' => 5,
        // How long a symbolicated frame stays cached (seconds).
        'cache_ttl' => 86400,
    ],
];
