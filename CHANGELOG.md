# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.2.5] - 2026-12-12

> **2.2.4 was never published.** It was prepared, tagged and then withdrawn
> before any asset existed: GitHub's immutable-release protection had already
> claimed the `v2.2.4` tag, so the ref could not be recreated and no release
> could be published under it. The content of this release is exactly what
> 2.2.4 was meant to be, and 2.2.4 is skipped in the version history.

### Fixed
- **Boolean settings no longer crash the lifecycle command.** Both
  `isAutoSuspendEnabled()` and `isNotifyOwnerOnSuspendEnabled()` declared a
  strict `: bool` return but returned `config(...)` directly. `env()` only
  converts the literal words `true` and `false`, so any other `.env` value
  (`=1`, `=yes`, or `=` — which is what the panel's settings dialog writes for
  a toggle that is switched off) reached the return statement as a string and
  aborted `pelican:process-server-expiration` with
  `Return value must be of type bool, string returned`. Both settings now go
  through one shared normalization boundary (`Support\ConfigBoolean`) that
  keeps native booleans, understands `true`/`false`, `1`/`0` and `yes`/`no`,
  keeps the documented default when the key is absent, and resolves anything
  else to **false** — an unusable value can never switch automatic suspensions
  on by accident. No `(bool)` cast is involved: `(bool) 'false'` is true.
- An explicit `null` in the environment (`SERVER_EXPIRY_AUTO_SUSPEND=null`, which
  Laravel's parser maps to PHP null) is treated as malformed configuration and
  resolves to `false`. It previously read as "not configured" and therefore as
  the documented default `true`, which would have enabled automatic suspensions
  on a value the plugin does not understand. A genuinely absent key still keeps
  the documented default.
- The owner-facing Expiration page read the same setting with a naive `(bool)`
  cast, so with `SERVER_EXPIRY_AUTO_SUSPEND=false` it still showed a
  "suspension in …" countdown for a server the scheduler would never suspend.
  It now uses the same boundary.
- The plugin settings dialog now receives real booleans from
  `getSettingsFormData()` instead of the raw `.env` string, so a saved "off"
  toggle is not rendered as "on".
- `SERVER_EXPIRY_NOTIFY_ON_SUSPEND=false` is now honoured by the scheduled
  lifecycle. The consolidated command dispatches `ServerSuspendedByExpiration`,
  whose listener sent the owner notice unconditionally; only the standalone
  `pelican:suspend-expired-servers` command checked the setting. The listener
  now skips the notice and closes the idempotency claim as `sent`, so a
  suppressed notice is never retried.
- **The notification listeners were never wired to their events.**
  `ExpirationServiceProvider::boot()` registered `Event::listen()` for
  `ExpirationSet`, `ExpirationCleared`, `ServerRenewed`, `ExpirationWarning` and
  `ServerSuspendedByExpiration` without importing those classes, so `::class`
  resolved inside the `Providers` namespace and the listeners were attached to
  `SquadronStrike\ServerExpiry\Providers\<Event>` — event names nothing ever
  dispatches. No owner warning or suspension notice could fire, and the
  listeners' log lines were dead. The five imports are added; the panel-level
  lifecycle tests now prove the chain end to end (command → event → listener →
  notification).
- `ServerRenewedListener` and `ExpirationSetListener` interpolated an
  `ExpirationDate` value object into a log message, which throws
  "Object of class ... could not be converted to string". The defect was
  invisible while the listeners were unwired; once wired it broke the admin
  renew action. Both now format the date (or "permanent").
- `ReflectionMethod::setAccessible()` removed from a test helper; it has had no
  effect since PHP 8.1 and is deprecated in PHP 8.5.

### Added
- `plugin.json` declares `"api_version": 1` (integer). The panel's Plugins table
  no longer shows "plugin.json does not declare an api_version, assuming 1".
- Regression coverage for the configuration boundary: `ConfigBooleanTest`,
  `BooleanConfigBoundaryTest` (the full true/false/'true'/'false'/'1'/'0'/
  'yes'/'no'/missing/invalid/null matrix against the real repository, for both
  settings), `AutoSuspendLifecycleGateTest` (real repository + real service:
  enabled allows suspension, disabled and malformed never do, grace 0 still
  suspends, positive grace still defers), `Source\ConfigBooleanBoundaryTest`
  (guards against a new `(bool) config(...)` or a raw `return config(...)` in a
  bool method), `Source\PluginManifestTest` (api_version is the integer 1,
  update_url is the canonical domain, every other manifest property unchanged),
  and `tests/Filament/ServerExpiry/LifecycleCommandTest`, which runs the real
  `pelican:process-server-expiration` command against a real panel and asserts
  suspension, warning processing, owner notices and grace handling for enabled,
  disabled and malformed configuration.

### Changed
- Settings form fields no longer declare `->default(...)`, matching the
  convention Pelican's official plugins adopted for panel v1.0.0-rc.3
  (`pelican/plugins@c2c6547`). The panel fills the settings modal from
  `getSettingsFormData()`, so defaults were redundant; values shown and
  saved are unchanged on every supported panel version.
- `plugin.json` now points `update_url` at the canonical Pelican domain,
  `https://pelican.dev/plugins/server-expiry/update.json` (the Hub moved to
  `pelican.dev`; `hub.pelican.dev` still serves the same feed). The update feed
  itself (`update.json`) is unchanged. README Hub links point at
  `https://pelican.dev/plugins/server-expiry`; the changelog entries below keep
  the URL that was current when each release shipped.

### Compatibility
- Verified against Pelican Panel v1.0.0 (stable): the full Filament feature
  suite (63 tests, 262 assertions) runs green against a real panel checkout on
  PHP 8.4, including the lifecycle command tests. Minimum supported panel
  version remains `1.0.0-beta38` (`panel_version: ^1.0.0-beta38`).
- Standalone suite: 431 tests / 1435 assertions pass on PHP 8.3.32, 8.4.23 and
  8.5.8 with no deprecations, and `php -l` is clean for all 139 plugin PHP files
  on 8.3 and 8.5.
- Previously verified against Pelican Panel v1.0.0-rc.3 and v1.0.0-rc.4: the
  plugin manifest schema, plugin api version 1, the `HasPluginSettings`
  contract, the `CanCustomize*` registration hooks, `SuspensionService`, and the
  Application API request base the plugin builds on are unchanged or
  signature-compatible.

## [2.2.3] - 2026-10-19

Patch release that republishes the already-merged v2.2.1 content under a new
tag and makes the test suite acceptable to the Pelican Hub source scan. There
are no application code changes.

### Changed
- `plugin.json` now points `update_url` at the Pelican Hub feed,
  `https://hub.pelican.dev/plugins/server-expiry/update.json`.
- `v2.2.2` was never published: its draft release predates the Hub scan fix,
  so this release supersedes it.

### Fixed
- The test suite no longer calls `proc_open`, `fwrite`, `unlink` or `mkdir`.
  The real-parent inheritance check now loads the parent in-process and gates
  each request class against the audited declarations before autoloading it, so
  the suite runs in environments that forbid process execution and filesystem
  writes without weakening the contract coverage.
- Release archives are built from an explicit allowlist
  (`scripts/package-release.php`) that refuses `tests/`, `tools/`, `vendor/`,
  CI files and other development paths.

### Included from v2.2.1
- Application API request classes now declare the parent-compatible
  `?string $resource` property and `rules(): array` return type required by
  Pelican's `ApplicationApiRequest`, eliminating the inheritance fatals (PR
  #10). Regression coverage includes a source-level declaration guard, a
  runtime inheritance check against the real Pelican parent, and
  negative-control fixtures.
- The previously unreleased v2.2.0 webhook hardening: atomic delivery claims
  with a five-minute lease, recovery of abandoned final attempts, the
  `X-Webhook-Delivery-ID` header, timeout/URL boundary fixes, and the
  associated regression coverage.

## [2.2.1] - 2026-10-18

This is the first published release of the v2.2 line; it includes the v2.2.0
webhook work plus the Application API compatibility fixes.

### Added
- **Crash-safe webhook delivery claims.** A delivery is claimed with an atomic
  conditional UPDATE before the HTTP request, so two overlapping workers cannot
  both send it. The claim carries a random token and a five-minute lease; a
  worker that lost its lease can no longer overwrite the outcome of the worker
  that took over.
- **Recovery for abandoned final attempts.** A worker that died while holding a
  delivery's last permitted attempt used to leave the row permanently stranded
  (never retried, never finalized, failure never counted). The scheduler now
  closes those rows out as failed exactly once and updates the endpoint's
  failure counter in the same transaction.
- `X-Webhook-Delivery-ID` header: a stable per-delivery identifier repeated on
  every retry, so receivers can deduplicate the duplicate sends that
  at-least-once delivery can produce.
- Integration coverage for the delivery lifecycle (claims, leases, recovery,
  retry budget, rollbacks, stale workers) and for the configuration and URL
  boundaries.

### Changed
- The webhook HTTP timeout is capped at **60 seconds** in both the settings form
  and the configuration boundary, so one hung endpoint cannot stall a whole
  sequential retry pass.
- The support URL setting is restricted to `http`/`https` at both the settings
  form and the configuration-use boundary; other schemes hide the owner-facing
  action instead of rendering an unsafe link.
- Delivery finalization and the endpoint failure counter are committed in one
  short transaction (with no network I/O inside it), and a success only resets
  the endpoint counters when the worker still owns the claim.
- The admin Deliveries table derives a **Processing** state from a live claim,
  and its Retry filter is claim-aware.

### Fixed
- `max_attempts` was off by one: rows started at `attempt = 1` and were
  incremented again before the first send, so `max_attempts = 3` permitted only
  two sends and `max_attempts = 1` permitted none (and could never reach a
  terminal state). `attempt` now counts attempts already consumed and
  `max_attempts` is the exact number of HTTP sends, including the initial one.
- A success whose endpoint write failed could be recorded as a success the
  endpoint never counted; the outcome and the counter now roll back together.
- `SERVER_EXPIRY_GRACE_HOURS` values that could not be parsed as a non-negative
  integer now clamp to `0` instead of crashing the expiration command.
- Warning thresholds now accept the comma-separated form written by the
  settings UI and ignore duplicate, non-numeric or non-positive entries instead
  of throwing.
- Application API request classes now declare the parent-compatible
  `?string $resource` property and `rules(): array` return type required by
  Pelican's `ApplicationApiRequest`, eliminating the inheritance fatals that
  broke the Application API endpoints.

### Upgrade Notes (v2.1.x → v2.2.1)

- Migration `009_add_claim_to_webhook_deliveries_table` adds the nullable
  `claim_token` / `claimed_at` columns and an index to `webhook_deliveries`.
  Existing rows are preserved; nothing is re-sent by the upgrade.
- `X-Webhook-Delivery-ID` is added to requests; the payload, method and other
  headers are unchanged.

## [2.1.0] - 2026-09-18

### Added
- Redesigned owner-facing **Expiration page** (read-only dashboard): a
  state-specific hero for all six lifecycle states — Permanent (∞ badge with a
  subtle green ambient glow, exclusive to that state), Active, Expiring Soon,
  Expired, Grace Period and Suspended — plus a live countdown (Alpine,
  display-only, server-rendered fallback), a real-data lifecycle timeline
  (configured warning thresholds, the expiration moment and the actual
  auto-suspension moment), status summary cards, a suspension-reason banner,
  dark/light mode support, mobile-friendly layout and reduced-motion support.
  All state is precomputed on the server (`ExpirationView` view model built
  from `ExpirationService` and the tenant `Server` record); the Blade view is
  presentation-only.
- **Contact Support CTA** on the owner page, driven by the new
  `SERVER_EXPIRY_SUPPORT_URL` setting; hidden cleanly when the setting is
  empty. v2.1 remains provider-only for expiration changes — there is no
  self-service renewal.
- New `.env`-backed settings (also editable in the plugin Settings dialog):
  `SERVER_EXPIRY_WEBHOOK_MAX_ATTEMPTS`, `SERVER_EXPIRY_WEBHOOK_TIMEOUT`,
  `SERVER_EXPIRY_WEBHOOK_BACKOFF_BASE` (previously hardcoded constants) and
  `SERVER_EXPIRY_SUPPORT_URL`.
- **Scheduled automatic webhook retry**: `pelican:process-webhook-deliveries`
  runs every minute and re-attempts failed deliveries using the configured
  attempts and exponential backoff (previously only manual retry existed).
- Webhook endpoint **secrets are auto-generated on create** when left empty,
  so endpoints can no longer be created unsigned (editing never touches a
  stored secret). Pre-existing v2.0.x endpoints created without a secret keep
  `secret_key = NULL` and continue to send unsigned deliveries until a secret
  is set via the endpoint's edit form.
- Regression suites for the settings surface, webhook CRUD header actions and
  resource routing, the owner-UI contracts, the config/grace boundary, the
  lifecycle suspension decision and command wiring, webhook delivery
  persistence, and the scheduler-registered webhook retry — 103 tests /
  415 assertions.

### Changed
- **Webhook admin URLs** moved under the Server Expiry route hierarchy —
  `/admin/server-expiry/webhook-endpoints` and
  `/admin/server-expiry/webhook-deliveries` (previously
  `/admin/webhook-endpoint/webhook-endpoints` and
  `/admin/webhook-delivery/webhook-deliveries`). See *Upgrade Notes* below.
- Webhook Create/Save/Cancel actions now render as **header actions** in the
  native Pelican convention (icon + tooltip + visible label). Previously they
  were Filament form-footer actions, a surface Pelican panels leave unused, so
  the webhook Create and Edit pages had no visible submit control at all.
- The owner page form still chains Pelican's `ServerFormPage::form()`
  (tenant record binding preserved); presentation moved entirely into the view
  model.

### Fixed
- **Grace-period `TypeError`**: `SERVER_EXPIRY_GRACE_HOURS` configured via
  env/Settings reaches `config()` as a *string*, and the strict
  `GracePeriod::fromHours(int)` contract rejected it — crashing the admin
  Expiration tab, the owner page and the suspension scheduler whenever a grace
  period was configured. The repository now normalizes to `int` at the
  infrastructure boundary (domain contract unchanged).
- **`suspension_reason` was never stamped at runtime**: the `Server::updating`
  hook compared the enum-cast `status` attribute against a plain string value,
  so the strict comparison never matched and reason stamping/clearing silently
  never executed. The hook now normalizes enum and string values before
  comparing; expiration suspensions reliably stamp
  `suspension_reason = 'expiration'` again (verified end-to-end through the
  scheduler command).
- **Webhook deliveries could never be recorded**: the delivery model emitted
  Eloquent `created_at`/`updated_at` columns that migration `005` does not
  define, so every delivery insert failed with `Unknown column 'updated_at'`.
  Eloquent timestamps are now disabled on the model; timing remains in the
  explicit `queued_at` / `processed_at` / `next_attempt_at` columns. Signed
  delivery was verified end-to-end against a live receiver with an
  independent HMAC-SHA256 recomputation.
- Owner page crashes under the current Filament/Livewire stack: Blade's
  single-expression `@php(...)` form is not compiled there and Livewire renders
  conditional template regions in separate fragment scopes, so
  template-assigned variables never reached them ("Undefined variable $view").
  The view model and state icon are now passed as real view data
  (`getViewData()`), and the view assigns no local variables. Also replaced a
  non-existent `Illuminate\Support\CarbonImmutable` import with
  `Carbon\CarbonImmutable`.

### Upgrade Notes (v2.0.x → v2.1.0)

**Webhook admin URL change (breaking for bookmarks/links only).**

| Resource | Old URL (v2.0.x) | New URL (v2.1.0) |
| --- | --- | --- |
| Webhook Endpoints | `/admin/webhook-endpoint/webhook-endpoints` | `/admin/server-expiry/webhook-endpoints` |
| Webhook Deliveries | `/admin/webhook-delivery/webhook-deliveries` | `/admin/server-expiry/webhook-deliveries` |

- What to update: any admin bookmarks, dashboard links, or internal docs that
  point at the old URLs. Route names changed accordingly (now
  `resources.server-expiry.webhook-endpoints.*` /
  `resources.server-expiry.webhook-deliveries.*`).
- Navigation is unchanged: both resources remain in the admin sidebar group
  "Server Expiry".
- **Webhook receivers are unaffected**: delivery payloads, HTTP method and the
  `X-Signature` / `X-Timestamp` / `X-Webhook-ID` headers are unchanged.
- The Application API endpoints under `/api/application/servers/{server}/…`
  and the owner page route `/server/{server}/expiry-settings` are unchanged.
- No database migrations ship in 2.1.0; all new settings are additive env
  keys with safe defaults.

## [2.0.1] - 2026-09-16

### Fixed
- Pelican server IDs are integers, but the plugin contracts required strings
  under `strict_types`, causing `TypeError` crashes in the admin UI, the
  client Expiration page, the Application API, and the expiration scheduler.
  All service/repository/event contracts now accept `int|string`.
- Repository write operations silently no-opped when the plugin's schema
  columns were missing (masking incomplete installations). They now log and
  throw; reads keep a safe fallback while logging the condition. Schema
  checks are memoized per process.
- Expiration status UI hardening: the client page's status-color match now
  handles the `danger` state and includes a `default` fallback (previously an
  `UnhandledMatchError` for expired/suspended servers); the static status SVG
  is rendered correctly instead of escaped text; Bootstrap `badge-*` classes
  replaced with Tailwind-compatible styling.
- Added missing translation keys (`action_renew`, `action_extend`,
  `action_clear`, `suspension_label`, `state_suspended`, `state_active`,
  `none`).

### Changed / Security
- Client self-service **Renew** and **Set Expiration** actions were removed
  from the client Expiration page. Expiration changes remain
  provider/admin-controlled, matching the documented policy. Administrators
  manage expiration through the admin panel as before.


## [2.0.0] - 2026-09-13

### Added
- Domain-driven expiration core: `ExpirationService`, `ExpirationDate` value
  object, `ExpirationStatus` enum (PERMANENT/ACTIVE/WARNING/GRACE/EXPIRED/SUSPENDED),
  domain events and an Eloquent persistence layer.
- Webhooks: endpoint management (Filament resources), HMAC-SHA256 signed
  deliveries (`X-Signature`, `X-Timestamp`, `X-Webhook-ID`), per-endpoint event
  subscriptions, delivery tracking with failure recording and manual retry,
  SSRF protection on endpoint URLs.
- Application API: show / update / extend / renew / clear expiration endpoints
  under `/api/application/servers/{server}`, guarded by the panel's
  Application-API ACL (READ for show, WRITE for mutations).
- Consolidated lifecycle command `pelican:process-server-expiration`
  (warnings + expiration suspension in one idempotent scheduler run).
- `suspension_reason` stamping (`expiration` vs `manual`); only
  expiration-based suspensions are auto-revived on renewal.
- Notification idempotency claim table for warnings/suspension notices.
- PHPUnit test suite (domain status matrix, timezone normalization,
  remaining-time semantics, HMAC signing, migration ordering invariants).

### Fixed
- Scheduler: single consolidated command registered (legacy duplicate
  registrations removed); lifecycle never suspends before expiration + grace.
- Client Expiration page authorization now owner-based (previously relied on a
  root-admin server policy that 403'd non-admin owners).
- Admin server list/edit actions no longer misuse `Gate::authorize()` as a
  boolean; status badges use shared domain color semantics.
- API routes use the panel's real application-API middleware stack (the
  previous `auth:application` guard does not exist) and return 422 (not 500)
  when extending a permanent server.
- Migrations: unique sequential prefixes (duplicate `007` renamed), MySQL-safe
  JSON column (no DEFAULT on JSON), safe NOT NULL conversion with identifier
  backfill.
- Webhooks: HMAC signing uses the real secret (previously a masked
  `********` placeholder), Filament resources actually registered with the
  admin panel, retry action functional, `events = NULL` handled safely.
- Webhook payload serialization no longer calls the nonexistent
  `ExpirationDate::toString()` (fatal on dispatch).

### Changed
- Expiry helpers deprecated in favor of `ExpirationService`.
- README documents API contract, webhook behavior, upgrade path and known
  limitations.

## [1.1.0] - 2026-08-16

### Added
- Server expiration settings reachable from Admin Area → Plugins (`.env`-driven):
  auto-suspend toggle, grace period, warning days, owner notification on suspension.
- Grace period support: a configurable number of hours granted after expiration
  before the server is actually suspended.
- Automatic revival of expiry-suspended servers when an admin sets a new (future)
  expiration date via Edit Server → Expiration.

### Changed
- Warning thresholds are now configurable (`SERVER_EXPIRY_WARNING_DAYS`, default `7,3,1`).
- Suspension banner replaced the generic conflict banner on the client panel when
  a server expired.

### Fixed
- Owner notifications (warning + suspension) now use Laravel's queued notifications.
- Idempotent warning delivery per threshold per server (`expiry_warning_day`).

## [1.0.0] - 2026-01-01

### Added
- Initial release: expiration date field on servers, expiry status badges in the
  admin server list, client-facing expiration page, auto-suspension via
  `SuspensionService` and expiry warnings by mail + in-panel notification.