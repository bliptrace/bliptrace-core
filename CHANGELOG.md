# Changelog

All notable changes to `bliptrace/core` will be documented in this file.

## [Unreleased]

### Added
- Device monitoring (ADR-004): `devices` table (latest state per device, written by bliptrace-api),
  `DeviceStatus`, and `bliptrace:devices:check` (every minute), which moves devices between online,
  app stopped, not reporting and unknown, and sends one alert per project for all devices that
  changed together. Devices behind a silent gateway become unknown without an alert.
- Traffic monitoring add-on billing (ADR-003): a monthly or yearly Stripe subscription per ingest
  key (`BillingProvider::trafficCheckoutUrl()`, `STRIPE_PRICE_TRAFFIC_MONTH`,
  `STRIPE_PRICE_TRAFFIC_YEAR`), stored in `traffic_subscriptions`. `IngestKey::monitorsTraffic()`
  answers whether it is on. Custom `BillingProvider` drivers must add the new method.
- Traffic storage and reads: `traffic_series` and `traffic_points` (one-minute totals), hourly and
  daily totals, compression and retention run by TimescaleDB Community when it is installed; plain
  PostgreSQL and sqlite get views instead and no automatic retention. Read with `TrafficTotals`.
- `CancelTraffic` (end of the paid period), `MoveTraffic` (to another key of the project) and
  `bliptrace:traffic:purge` (daily; deletes totals 30 days after an add-on ends). `ArchiveProject`
  and `PurgeProject` cancel the project's add-ons first and stop if Stripe refuses.
  `BillingProvider::cancelSubscription()` is new: custom drivers must add it.
- `occurrences.ingest_key_id`: which application sent an event. Null for events before this version.
- Linear two-way issue sync (`TrackerProvider::Linear`, `LinearIssueTracker`): GraphQL API with a
  personal API key, settings `team_key`. Tickets are stored by identifier (ENG-123); close moves the
  issue to the team's first `completed` workflow state, reopen to its first `unstarted` (else
  `backlog`) state. Inbound Issue webhooks are verified with the `Linear-Signature` HMAC and a
  5-minute `webhookTimestamp` window, and only workflow-state changes in the connected team count.
  `bliptrace.trackers.linear_api_url` is configurable.
- AI explanations of issues (off by default, `BLIPTRACE_AI_ENABLED`): `ExplainIssue` asks the
  `IssueExplainer` driver (default `AnthropicIssueExplainer`, Claude Messages API with structured
  output and server-side refusal fallback; `ArrayIssueExplainer` for tests) for a summary, likely
  cause and suggested fix, and stores it on the issue (`ai_explanation`, `ai_explained_at`). Only
  the scrubbed exception type and message, top frames (file, line, function), release,
  environment, level and counts are sent; never request data, headers, breadcrumbs or user data.
  Each account must opt in (`SetAccountAi`, `accounts.ai_enabled_at`), and calls are limited per
  account per hour (`bliptrace.ai.per_account_per_hour`, default 20). Config under `bliptrace.ai`;
  the API key is `ANTHROPIC_API_KEY`. `EntitlementGate` answers `ai_explain` from the Business
  (custom MCP) unlock.
- Logs. New append-only `log_records` table, range-partitioned monthly on `logged_at` like
  `occurrences`, written by the Go ingest API (`POST /v1/logs`, already scrubbed) and read
  through `Logs\LogStore` (`search()` by time window, level, substring, attribute key=value,
  trace/request id; `find()`; `levelCounts()`), returning `Logs\LogRecord` values.
  `bliptrace:logs:maintain` (scheduled daily) keeps two months of partitions ahead and removes
  records older than `bliptrace.logs.retention_days` (default 14, one value for every account).
  `PurgeProject` also deletes a project's log records.
- JavaScript source maps. `UploadSourceMapFile` stores a source map or minified file per project
  and release on a private disk (`bliptrace.source_maps.disk`, 40 MB and 500 files per release
  by default) in the new `source_map_files` table (`SourceMapFile`, `SourceFileKind`); a map is
  fully decoded at upload so a bad one is refused then. Names are matched as browsers load them:
  `~/path` on any host, or a full URL. `Symbolicator` maps frames back to the original file,
  line and function at read time with a pure-PHP v3 `SourceMapConsumer` (no new dependency),
  adds scrubbed context lines from `sourcesContent`, caches each position by map checksum, and
  falls back to the minified frame on any problem. Columns come from `context.frame_columns`,
  which the Go ingest API fills for Sentry SDK traffic. `DeleteSourceMapFile`; `PurgeProject`
  also deletes a project's stored maps.
- Event quotas (off by default, `BLIPTRACE_QUOTAS_ENABLED`): fair-use monthly ceilings per
  account (`bliptrace.quotas.monthly_events`: free 50k, team 500k; an entitlement's
  `monthly_event_limit` overrides) and a per-project spike cap (`bliptrace.quotas.spike_per_minute`,
  default 1000/min; a project's `spike_limit_per_minute` overrides). Effective values are
  written to the new `account_quotas` table (`SyncAccountQuota`, on account/entitlement save and
  hourly), which the Go ingest API reads with the ingest key. The API upserts monthly counters
  into the new `project_usage` table (accepted, dropped_quota, dropped_spike, ignored).
  `QuotaUsage` reads them; `bliptrace:quotas:check` (hourly) fires `QuotaThresholdReached` once
  per month at 80 % and 100 % (`bliptrace.quotas.warn_at_percent`) for the host app to e-mail
  owners.
- Custom grouping rules: `grouping_rules` table, `GroupingRule` model, `GroupingMatch`
  (exception type, message, file path, tag) and `GroupingAction` (group, split, ignore) enums.
  Actions `SaveGroupingRule`, `ReorderGroupingRules` (incl. `move()`), `PreviewGroupingRule`
  (matches over the last 7 days' occurrences). `SafeRegex` accepts only RE2-compatible,
  linear-time syntax (no backreferences, lookaround, atomic/possessive, recursion; repeats ≤ 1000;
  255 chars). `GroupingRuleMatcher` is mirrored by the Go ingest API; `RecordOccurrence` applies
  the rules and now returns `null` for an ignored occurrence.
- Two-way issue tracker sync with **GitHub Issues** and **Jira Cloud** (`IssueTrackerProvider`,
  `TrackerRegistry`, `ArrayIssueTracker` for tests). Per-project `TrackerConnection` with
  encrypted credentials and webhook secret; `CreateTrackerTicket` opens a PII-scrubbed ticket
  that links back; resolving an issue closes its tickets and reopening (or a regression)
  reopens them (queued `SyncTrackerTicket`, retries); `HandleTrackerWebhook` verifies the
  `sha256=` HMAC, records each delivery once in `tracker_events`, and mirrors close/reopen
  onto the issue without echoing it back. Optional auto-create for new issues matching
  level/environment/release filters. Migrations `000035`–`000037`.
- `ReleaseHealth::releases()` / `forRelease()`: per release and environment, error events,
  errors per hour, affected users, new issues, deploy time and adoption (share of the
  environment's errors in the last 24 h). Crash-free rate stays null until SDKs send sessions.
- Status pages: `status_pages`, `status_page_components`, `status_incidents` and
  `status_incident_updates` tables; models `StatusPage`, `StatusPageComponent`, `StatusIncident`,
  `StatusIncidentUpdate`; enums `StatusLevel` (unknown, operational, degraded, outage) and
  `StatusIncidentStatus` (investigating, identified, monitoring, resolved). Actions
  `SaveStatusPage`, `DeleteStatusPage`, `AddStatusPageComponent` (own project's uptime or
  heartbeat monitors only), `MoveStatusPageComponent`, `RemoveStatusPageComponent`,
  `OpenStatusIncident`, `PostStatusIncidentUpdate`, `DeleteStatusIncident`.
  `StatusPageSnapshot` builds the public view: overall level, per-component 90-day bars and
  uptime, active and recent incidents, with no ids, monitor URLs or tokens.
- `monitor_daily_stats`: one row per monitor per UTC day (checks, failures), written by
  `RunUptimeChecks`, `RecordHeartbeat` and `CheckMissedHeartbeats` through `MonitorHistory`.
- Alert channels `discord` (incoming webhook, mentions disabled), `teams` (Workflows webhook,
  Adaptive Card) and `pagerduty` (Events API v2, one dedup key per issue so repeat alerts update
  the same incident; fatal → critical, error → error, warning → warning, else info).
- Alert payloads carry the issue's `level` and `environment`.
- Snooze: `SnoozeIssue` mutes an issue until a time, until N more occurrences, or whichever
  comes first. `bliptrace:issues:wake` (scheduled every minute) reopens it; any explicit status
  change ends the snooze. New `issues` columns `snoozed_until`, `snooze_threshold`,
  `snooze_baseline`.
- Issue comments: `issue_comments` table, `IssueComment` model, `AddIssueComment` action.
- `IssueTimeline` query: first seen, regression, status and assignee changes, and comments,
  newest first.
- Heartbeat (cron) monitors: `heartbeat_monitors` table, `HeartbeatMonitor` model and
  `HeartbeatStatus` enum (new, up, down, paused). A job pings its secret token (`RecordHeartbeat`,
  success or failure); `bliptrace:heartbeats:check` (scheduled every minute) marks Up monitors
  Down once interval + grace has passed. Actions `SaveHeartbeatMonitor`, `SetHeartbeatPaused`,
  `RotateHeartbeatToken`. `HeartbeatAlerter` sends `heartbeat_missed`, `heartbeat_failed` and
  `heartbeat_recovered` to the project's enabled non-spike alert rules, once per outage.
- PagerDuty: heartbeat outages share a `bliptrace-heartbeat-<uuid>` dedup key and recovery
  resolves the incident. Webhook payloads include `monitor` for heartbeat events.

## [0.5.0] - 2026-12-14

### Changed
- Spike alerts are windowed: a rule with `threshold` fires when the issue has at least that many
  occurrences in its last `window_minutes` (default 60), then is held back for `cooldown_minutes`
  (default: the window) through the cache. Before, it fired only when the lifetime
  `occurrences_count` was *exactly* the threshold, so a scan that saw 51 of a 50 threshold never fired.
- `PiiProtectionScrubber` splits camelCase / PascalCase key names before matching, so `accessKey`,
  `APIKey` and `privateKeyId` are redacted by name (parity with bliptrace-api).

### Added
- `AlertConditions`: typed view of `alert_rules.conditions`, with `levels`, `environments` and
  `releases` filters (empty = any) matched against the issue's own columns.
- `OccurrenceCounter` contract (`countSince`), implemented by `PostgresOccurrenceStore` and injected
  into `AlertDispatcher` (kept separate from `OccurrenceStore` so host test doubles keep working).

## [0.4.0] - 2026-12-03

### Changed (breaking)
- Renamed from g8scope to Bliptrace: package `bliptrace/core`, namespace `Bliptrace\Core\`, provider
  `BliptraceCoreServiceProvider`, config file `config/bliptrace.php` (key `bliptrace.*`, publish tag
  `bliptrace-config`), command `bliptrace:occurrences:maintain`. Requires `bliptrace/contracts` ^1.2.
- The `G8SCOPE_*` env fallback is removed: only `BLIPTRACE_*` names are read.

### Added
- `SetIssueStatus` and `AssignIssue` actions (bliptrace-app#126).

## [0.3.4] - 2026-11-25

### Changed
- Seats are sold as a Stripe subscription: `StripeBillingProvider` opens Checkout in `mode=subscription` for
  `seats` (metadata mirrored onto the Subscription); endpoint unlocks stay one-time `mode=payment` (ADR-002:
  Stripe only, USD). `STRIPE_PRICE_SEAT` must now be a **recurring** USD Price.

### Added
- `RevokeSeats` action and handling for `customer.subscription.deleted`: seats bought through the subscription
  are taken back once (idempotent via `billing_events`), never below the owner's seat.

## [0.3.3] - 2026-11-23

### Changed
- New ingest keys use the prefix `blip_` (`IssueIngestKey::PREFIX`); the old `g8s_` is kept as
  `IssueIngestKey::LEGACY_PREFIX`. Existing `g8s_` keys keep working — the ingest API looks keys up by hash only.
- The default key provisioned on project creation and the key re-issued by `SwitchEndpoint` now go through
  `IssueIngestKey`, so they carry the prefix too.

### Added
- Migration `add_prefix_to_ingest_keys`: `ingest_keys.prefix` (string 16, default `g8s_`), so existing rows
  backfill to `g8s_` and keep displaying as `g8s_…`; new keys store `blip_` explicitly. Hosts should show
  `$key->prefix` instead of the constant.

## [0.3.2] - 2026-11-23

### Changed
- Environment variables renamed from `G8SCOPE_*` to `BLIPTRACE_*` (same suffix): `BLIPTRACE_API_URL`,
  `BLIPTRACE_MCP_URL`, `BLIPTRACE_BILLING_DRIVER`, `BLIPTRACE_BILLING_SUCCESS_URL`, `BLIPTRACE_BILLING_CANCEL_URL`,
  `BLIPTRACE_BILLING_TAX`, `BLIPTRACE_DEFAULT_FREE_SEATS`, `BLIPTRACE_G8DESK_URL`/`_TOKEN`/`_ORG`/`_PRODUCT`,
  `BLIPTRACE_OCCURRENCES_RETENTION_DAYS`, and the test-only `BLIPTRACE_PG_*`. The old `G8SCOPE_*` names are still
  read as a fallback and will be removed once production is switched. Config keys (`config('g8scope.*')`) are unchanged.

## [0.3.1] - 2026-11-22

### Added
- `PurgeProject` action: permanently deletes a project after it has been archived, purging the
  FK-less append-only tables (`occurrences`, `web_vitals`, `transactions`, `metric_points`, plus any
  host-app tables passed in) in chunks by `project_id`, then force-deleting the project row (FK
  tables cascade). Run it delayed after `ArchiveProject`, never in place of it: the Go ingest caches
  key lookups, so an immediate hard delete breaks the next multi-tenant flush on the issues FK.

## [0.3.0] - 2026-11-22

### Added
- Integration API support (bliptrace-app `/api/v1`):
  - migration `add_integration_api_support`: `projects.external_ref` (partial unique per
    account among live projects), `projects.environment`, `projects.deleted_at`;
    `issues.regressed_at`; new `deploys` table + `Deploy` model (`Project::deploys()`).
  - Actions: `CreateProject` (idempotent on `external_ref`, drops the observer's
    unrevealable key), `IssueIngestKey` (`g8s_` prefix, hash only, plain returned once),
    `RevokeIngestKey` (idempotent), `ArchiveProject` (soft delete + revoke keys),
    `RecordDeploy`.
  - `PostgresOccurrenceStore::countsSince()` — per-project event counts for a window.

### Changed
- `Project` uses `SoftDeletes`; archived projects drop out of every Eloquent query.
- `EloquentIssueStore` stamps `regressed_at` when a resolved issue reoccurs. The Go ingest
  (`bliptrace-api`) does not set it yet — follow-up.

## [0.2.3] - 2026-11-03

### Fixed
- Scrubber parity with the Go ingest scrubber (`bliptrace-api` 4af40fa); the Pest vectors
  now mirror `scrub_test.go` TestText / TestScrub one for one (same names, order, outputs):
  - free-text `<word>[=:]value` uses the same key rule as key names (so `monkey=5`,
    `keyboard_layout=us` are kept, `X-Api-Key: …` is masked); a `Bearer `/`Basic ` prefix is
    skipped; a value cannot start with `:` (`Authenticate::handle` is kept);
  - `auth` redacts as a key substring (as in Go); `key` only as a whole `_` token;
  - decoding matches Go: tokens containing `%`, `&`, `\u0040` or `\x40`; HTML-unescaped,
    then path- and query-unescaped candidates, up to 3 levels; masked by character count;
  - an integral float (`4111111111111111.0`) is scanned as plain digits;
  - truncation at 64 KiB never splits a UTF-8 character.

### Known gaps
- camelCase keys (`accessKey`) are not split, so they are not redacted by name (same in Go).

## [0.2.2] - 2026-11-03

Security-review fixes F1–F5. The scrubber changes mirror `bliptrace-api/internal/scrub`;
both are tested against the same vectors.

### Security
- **F1 (High) scrubber bypasses closed** in `PiiProtectionScrubber`:
  - key names are normalised (lower-case, `-` → `_`, `HTTP_` stripped) and redacted on any
    fragment: password, passwd, pwd, secret, token, authorization, api_key, apikey, cookie,
    session, credential, private; `key` / `auth` only as a whole `_` token (`x_api_key`,
    `access_key`, `PHP_AUTH_PW` redacted; `monkey`, `keyboard_layout`, `author` kept).
    `csrf_token` is now redacted;
  - int/float values are scanned; a masked number is stored as the masked string;
  - URL-, HTML-entity- and JSON-escape-encoded tokens (`ali%40example.com`, `ali&#64;…`)
    that decode to PII are masked whole;
  - card / IC / phone use digit lookarounds instead of `\b` (`card_4111…`, `ic900101-14-5678`);
    IC with spaces; phones as `(012) 345 6789` and `012.345.6789`;
  - free-text credentials: any word ending in secret/password/passwd/pwd/token/key followed
    by `=`/`:` (`client_secret=`, `DB_PASSWORD=`, `_token=`), and `Authorization: Basic …`.
- **F2** credential detectors run on the whole string before UUID protection, so
  `Bearer <uuid>` / `api_key=<uuid>` are masked; other UUIDs stay intact.
- **F3** fail closed: a regex error replaces the value with `[REDACTED]`, increments
  `PiiProtectionScrubber::$failures` and logs a warning without the value. Values are capped
  at 64 KiB (remainder → `[TRUNCATED]`). The email pattern no longer backtracks
  quadratically (20 KB pathological input < 200 ms with `pcre.jit=0`).
- **F4** `MaintainOccurrencePartitions` is session-time-zone independent: timestamptz
  comparisons bind ISO-8601 strings with an offset, the partition move runs under
  `SET LOCAL TIME ZONE 'UTC'`, and rows move with `insertUsing` (bound) instead of `toRawSql()`.
- **F5** per-project retention: partition drops use the longest **granted** entitlement
  only; rows past each project's own retention (granted entitlement, else the config default)
  are deleted in batches of 5,000 by primary key. Counts are logged before any `DROP TABLE`.

### Added
- `g8scope:occurrences:maintain --dry-run`.

### Changed
- The maintenance action's result gains `deleted` and `dry_run`.

## [0.2.1] - 2026-11-03

### Fixed
- `PiiProtectionScrubber` now masks exactly like the Go ingest scrubber
  (`bliptrace-api/internal/scrub`), tested against the same vectors:
  - cards: only Luhn-valid 13–19 digit runs (arbitrary 16-digit ids are kept);
  - MyKad/IC: undashed 12-digit form with a valid month/day guard;
  - phones: MY `+60`/`60`/`0` with space or dash groups, and generic E.164;
  - credentials in free text: Bearer, JWT, `sk_live_`/`ghp_`/`github_pat_`/`xox?-`/`AKIA…`,
    `password=` / `api_key:` / `token=` values (`csrf_token` untouched);
  - canonical UUIDs are protected anywhere inside any string;
  - IPv4 only when every octet ≤ 255.
- `event_id` / `occurred_at` are preserved only at the top level of the envelope;
  a nested `extra.event_id` is now masked (security-review Low).

### Added
- `ProjectRole::permissions()` / `ProjectRole::can(string $ability)` — the
  project-RBAC ability vocabulary (view, triage, manage_keys, manage_members,
  manage_rules, update, delete) consumed by the web app's `ProjectPolicy`.
- Initial scaffold: service provider with config publishing.
- Domain enums with `label()` / `color()`: IssueStatus, Level, Environment,
  ProjectRole, EndpointType, ReportType, SupportStatus.
- `HasDualKey` trait (UUID public / bigint internal).
- Driver contracts: Fingerprinter, Normalizer, Scrubber, IssueStore,
  OccurrenceStore, EndpointResolver, EntitlementGate, SupportProvider,
  ReportGenerator, Notifier.
