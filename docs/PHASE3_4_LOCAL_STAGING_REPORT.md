# Phase 3.4 — Local staging report

Date: 2026-11-21. Scope: local Mac only. No production deployment, provider credential, payment, tunnel, commit or push was used.

## Environment and isolation

| Check | Result | Evidence |
|---|---|---|
| PHP/Composer | PASS | PHP 8.2.29 available at `/opt/homebrew/opt/php@8.2/bin/php`; default PHP 8.5.1; Composer 2.9.2. Use PHP 8.2 for this project. |
| PHP extensions | PASS | bcmath, ctype, curl, dom, fileinfo, filter, hash, mbstring, openssl, pcntl, pcre, PDO, pdo_mysql, session, tokenizer, xml, zip present. |
| MySQL | PASS | Local MySQL 9.4.0; dedicated `upi_saas_local_staging` database and database-scoped `upi_saas_local` user created. |
| Redis | BLOCKED | `redis-server`/`redis-cli` unavailable. Database cache, session and queue configured instead. |
| Node/npm/build | PASS | Node 24.7.0, npm 11.5.1 and copied Vite build manifest. No new frontend build was needed. |
| Isolated application | PASS | Snapshot at `~/Desktop/upi-gateway-saas-local-staging`; original `.env` and storage were excluded. New `.env` and login file are mode 0600. |
| Storage/cache/session/queue | PASS | Separate snapshot storage; database-backed cache/session/queue in dedicated staging database, unique cookie and cache prefix. |
| Fresh migration | PASS | All 27 migration files ran successfully in batch 1; `migrate:status` shows 27 Ran. |
| Synthetic seed | PASS | One synthetic admin created (`admin@local-staging.test`). No production or customer rows imported. |
| Local HTTP | PASS | Laravel server bound to `127.0.0.1:8787`; login and registration returned HTTP 200. Local HTTP requires `SESSION_SECURE_COOKIE=false`; use HTTPS for any non-loopback staging. |
| Queue/scheduler | PASS | One empty database queue worker run exited successfully; `schedule:list` shows webhook dispatch, pending order check, payload offload, log pruning and overdue billing. Continuous workers were not started. |

## Workflow verification

Existing automated feature tests were run in the isolated snapshot using SQLite test connections; they do not create real payments. Tests for registration, admin approval, trial, quota, subscription expiry/renewal, monthly/yearly invoices, payment submission and bank-record review, PDF and tenant isolation, refund verification, sandbox API/order simulation and sandbox webhook passed. These results demonstrate controlled application behavior only.

| Check | Result | Evidence / limit |
|---|---|---|
| Registration, approval, trial, plan, quota, expiry, renewal | PASS | `SaasPlanTest` and `SubscriptionEngineTest` passed. |
| Invoice, manual bank verification, refund verification, PDF | PASS | `ManualBillingTest` passed. Bank records were synthetic test evidence, not live settlement. |
| API authentication, internal sandbox order/callback simulation | PASS | `SandboxModeTest` passed. Simulated results are internal test responses, **not Paytm or PhonePe verification**. |
| Webhook outbox delivery/retry | FAIL | `WebhookOutboxTest`: 23 failed and 50 other focused tests passed (322 assertions). Failures raise `ValidationException: Add an active Live payment account before creating Live orders.` The test fixtures lack an active Live account after entitlement checks. Retry/delivery is not verified by this run. |
| MySQL end-to-end browser flow | NOT TESTED | Fresh MySQL schema and HTTP pages were checked; full browser workflow was not performed against MySQL. |
| Paytm/PhonePe sandbox | BLOCKED | Authorized provider sandbox credentials unavailable. No external request was made. |
| Public callback tunnel | NOT TESTED | `ngrok` is installed; no tunnel started. |

## Remaining risk

The webhook outbox suite fails and needs fixture or application investigation before staging sign-off. The local server is bound to loopback and does not prove HTTPS callback, provider settlement, or continuous worker behavior. No production readiness or external provider verification is claimed.
