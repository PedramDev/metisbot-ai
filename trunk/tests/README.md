# MetisBot AI Connector — Full Regression Tests

This directory contains the full local regression gate for the MetisBot WordPress connector. The gate is intentionally independent from a Production server: WordPress, WooCommerce, REST, wpdb, cron, HTTP and concurrency contracts are exercised by deterministic harnesses and isolated worker processes.

## Full gate

```bash
php tests/run.php
```

The master runner executes every PHP suite in `tests/suites`, the JavaScript admin suite, `node --check` for the production admin script, `php -l` for every distributed PHP file, and source-hygiene checks. PHP warnings, notices and deprecations fail the gate.

A successful run ends with:

```text
=== MASTER SUMMARY ===
...
RESULT=PASS
```

## Coverage model

The regression program covers:

- plugin load, activation, deactivation, uninstall and standalone cron runner, including failed-schema activation, re-entry repair, future-schema downgrade refusal and complete schedule/transient/lock/table residue cleanup;
- RuntimeVersion, FileVersion, DbVersion and SHA-256 distribution-manifest integrity;
- canonical `https://metisbot.ir` transport, HMAC signing, redirect blocking and HTTP failure classification;
- circuit breaker, retry-after, state-machine transitions, single half-open probes and real multi-process half-open contention;
- bounded runtime diagnostics and immediate connection/auth status;
- queue, DLQ, bounded batch manual retry, cursor CAS, latest-wins dedupe, explicit queue state-machine invariants, corrupt persisted-row/status recovery, authoritative queue-row event/cursor over poisoned payload metadata, schema-unavailable and runtime DB I/O fail-closed behavior across queue and durable sync-state transitions, cursor-scoped retry reconciliation reads, stale-LAST_INSERT_ID prevention, strict Store capability-policy parity, queued HTTP terminal/transient classification, Retry-After/backoff, serialization failure, worker lease-loss recovery and cleanup;
- real multi-process concurrency for leases, cursor allocation, concurrent queue upserts, single-row DLQ retry, Retry-All and retry-vs-newer-event races;
- WordPress posts, taxonomies, initial synchronization, fanout, permalink/site URL changes, strict hook ordering/accepted-args, scalar-safe legacy payloads, explicit Action-Scheduler-absent WordPress Cron fallback and re-entry without schedule drift;
- WooCommerce product, variation, taxonomy, order and shipment-tracking paths plus Basic/Pro capability gates, corrupt getter/metadata boundaries and customer-proof fail-closed behavior;
- operation without WooCommerce installed;
- exact REST route registration, authentication/authorization precedence, malformed and oversized header/query/verifier boundaries, pagination/date extremes, allowlisted persisted-state responses, no-cache operational responses, read-only GET side-effect invariants, stable status/health schemas, worker and diagnostic endpoints;
- Persian admin UI, bounded-DLQ wording, admin actions, notices, widget behavior, Persian/emoji round trips and browser-side clipboard/confirmation branches;
- sanitization, remote capability/policy trust boundaries, strict persisted booleans/lease timestamps, expiry/downgrade, unknown-key fail-closed behavior, malicious endpoints, redaction, path traversal, unexpected file/directory symlinks and malformed-manifest boundaries;
- standalone file metadata, exact PHP 7.4 compatibility token/API gates, SQL prepared-statement/injection boundaries and compatibility declarations;
- source-surface omission gates for all production class methods and literal Hook/Shortcode/REST registrations, plus mandatory depth suites for installation/schema resilience, uninstall residue, scheduler recovery, cross-feature isolation, queue poisoning and abuse budgets;
- feature-depth gates for every active feature definition, remote capability, webhook subscription, admin tab, REST route and operational subsystem;
- payload data-minimization allowlists, content/taxonomy checksums and bounds, and JSON encoder failure branches using WordPress-like harness semantics.

`tests/COVERAGE-MATRIX.md` maps the main product surfaces to their regression suites.

The suite does not claim instrumentation-based 100% line coverage because Xdebug/PCOV is not required. Instead it enforces a source-surface gate: a newly added production class method or literal registration without an explicit test reference makes the regression gate fail.

## Backend contract (plugin <-> MetisBot backend)

`tests/contract/` holds the golden fixtures shared with the MetisBot backend (`Tests/DeepSeekManualRAG.WooCommerce.RegressionTests`):

- `fixtures/plugin-requests.json` — every request the plugin sends to the backend (pairing, all webhook events, health report, remote log), produced by the plugin's real code with the fake secret `test-shared-secret`. The backend replays it against its real controllers.
- `fixtures/backend-responses.json` — the backend's real answers (pairing, pairing refusals, health, webhook accept/drop/plan/auth). Generated on the backend side; suite `127-backend-contract.php` replays it through the plugin.

```bash
php tests/contract/generate-backend-contract.php --check   # drift check, RESULT=PASS when the committed fixture is current
php tests/contract/generate-backend-contract.php           # regenerate after an intended change
```

After regenerating, copy `fixtures/plugin-requests.json` to the backend as `Tests/DeepSeekManualRAG.WooCommerce.RegressionTests/Fixtures/wordpress-plugin-requests.json`. When the backend's answers change, it writes `Fixtures/wordpress-backend-responses.json` (`METISBOT_CONTRACT_WRITE=1`); copy that file here as `fixtures/backend-responses.json`.

## Requirements

- PHP CLI
- Node.js

The plugin runtime remains compatible with its declared WordPress/PHP requirements; the local regression runner is an engineering tool and is executed with the available validation runtime.

## RUN FROM FRESH POWERSHELL 7

```powershell
pwsh -NoProfile -ExecutionPolicy Bypass -File "C:\path\to\metisbot-ai\tests\Run-MetisBot-Tests.ps1"
```

## Gettext files

`languages/metisbot-ai.pot` and the `fa_IR` / `fr_FR` `.po`/`.mo` files are generated from the admin string tables (`MetisBot_AI_Admin_Localization::catalog()`); suite `131` fails when they drift.

```bash
php tests/tools/generate-gettext.php --check   # RESULT=PASS when languages/ matches the string tables
php tests/tools/generate-gettext.php           # regenerate after changing an admin string
```
