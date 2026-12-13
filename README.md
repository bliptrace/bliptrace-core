# bliptrace/core

The **domain layer** for [Bliptrace](https://g8suite.com) — the central, runtime-agnostic
error-capture platform by Developers Hub Sdn Bhd. A Laravel composer package.

> `bliptrace-app` (the web dashboard) depends on this package. The `bliptrace-mcp` server delegates its
> gated writes to the web app, which executes them through this package — so **mutations, audit and
> PII scrub are single-sourced here** and the dashboard never drifts from the MCP. See spec §5, §18.

## Status

**In production use** by `bliptrace-app`. Ships the domain layer: models with the dual-ID trait,
enums, Actions, Observers, the Postgres issue and occurrence stores, the PII scrubber (parity with
the Go ingest), alerting (lifecycle, spike, SLO burn-rate and anomaly), entitlements, Stripe/manual
billing, g8desk support and reports — with a Pest/Testbench suite against Postgres. See
`CHANGELOG.md` for what each release added.

## Requirements

- PHP ^8.4 · Laravel ^12.0 or ^13.0 · PostgreSQL (tests and production)

## Install

```bash
composer require bliptrace/core
php artisan vendor:publish --tag="bliptrace-config"
```

## What's inside

| Group | Items |
|---|---|
| Enums (`label()`/`color()`) | `IssueStatus`, `Level`, `Environment`, `ProjectRole`, `EndpointType`, `ReportType`, `SupportStatus` |
| Concern | `HasDualKey` — UUID public / bigint internal (spec §17) |
| Contracts (driver seams) | `Fingerprinter`, `Normalizer`, `Scrubber`, `IssueStore`, `OccurrenceStore`, `EndpointResolver`, `EntitlementGate`, `SupportProvider`, `ReportGenerator`, `Notifier` |

Each contract is bound to a concrete driver by the app (array/stub driver in tests) — see
`config/bliptrace.php`.

## Testing

```bash
composer test     # vendor/bin/pest — Orchestra Testbench, SQLite :memory:
```

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

MIT. See [LICENSE](LICENSE).

---

_Developers Hub Sdn Bhd · devhub.my · bliptrace/core_
