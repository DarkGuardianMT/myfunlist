# MyFunList deployment guide

This is the single deployment reference for the private staging run and later public release. The staging workflow targets `https://lightcyan-snake-955164.hostingersite.com`; actual hosting readiness still requires the staging checks below. Complete the staging checklist before opening registration publicly.

## Automated staging deployment

Pull requests to `main` run [PR verification](../.github/workflows/verify-pr.yml) on the proposed merge. Documentation-only diffs pass Git consistency checks without installing application dependencies. Frontend changes run Node tests and a production build. Provider-only changes run PHP lint, Composer and provider/API tests. Shared backend, persistence, auth, schema and ambiguous changes run the guarded MariaDB job when appropriate. The full database job already includes the provider/API tests. The `PR verification` aggregate is available for future branch protection. The workflow never references staging credentials. Obsolete PR runs may be cancelled.

[Deploy staging](../.github/workflows/deploy-staging.yml) runs only after a push to `main`. Mandatory frontend tests, the staging production build and database-independent PHP tests run against that exact commit before SSH. Repository and server locks serialize activation. New pushes do not cancel active deployments. The host checks `origin/main` before preparation and again immediately before activation.

The existing staging secrets include `STAGING_SSH_HOST_KEY`, the owner-approved public host-key pin used by staging diagnostics. Missing or changed host keys block the connection. Verify any replacement through the hosting provider or another trusted channel before updating the secret. The Google Books browser key is provided only during the staging build.

Before the first use, the owner must install `~/myfunlist-staging-database.identity` with mode 600 by copying `database.identity` from the previously verified PR #29 private backup. Verify the source backup and target independently. Never derive the expected identity from the candidate connection as part of routine deployment. The check compares a fingerprint of database name, host, port and socket and requires the complete candidate migration ledger and the structural checks in `backend/database/readiness.php`. Add readiness requirements when adding a migration. The ledger contains version names and dates, so shape probes can detect listed missing or altered objects, while arbitrary DDL/data drift and earlier SQL text changes still need review.

The Hostinger checkout and web root must remain on the same filesystem under the staging account. Keep the existing PHP bridge and private environment/session configuration. Make a maintenance window available when approving a merge that triggers deployment. The workflow prepares Composer dependencies against the host platform and checks the candidate schema before blocking access. It adds content-hashed assets alongside older assets and preserves the original index, backend dependencies and release marker privately. With the HTTPS gate verified, it allows prior requests a short drain interval, then activates the backend and replaces the index. It keeps existing assets so open tabs can load their original chunks. Periodically review accumulated assets with the owner before pruning files still in use.

This is a maintenance-gated cutover on shared hosting. Apache/LiteSpeed rule propagation, PHP worker and OPcache behavior, in-flight requests and caches remain hosting dependencies. Validate those conditions on the first approved rollout and coordinate a worker refresh if old PHP code remains visible. The current bundle layout is `index.html` and flat, content-hashed `assets/`. Introducing other deployable public files requires an explicit handling decision.

The first rollout for PR #30 exposed a remote invocation failure before maintenance. Running the exact reviewed script by filename from a private directory completed that cutover. The PR #31 hotfix uploads the script with the bundle to the mode-700 incoming directory, sets the script to mode 600 and runs it by filename over pinned SSH. The first successful automated cutover completed on the second workflow attempt. The first attempt restored the original access rules before switching releases. Its recovery state pointed to the single public SPA maintenance probe, whose response status was unavailable. Before retrying a failed cutover, use the recovery checks below to confirm that the previous release is serving normally and no active rollout remains. On Hostinger, Composer used the PHP ZIP fallback because `proc_open` was disabled. Direct access to effective web-worker OPcache settings was limited. [PR #30 rollout](PROJECT_HISTORY.md#ci-and-deployment-reliability-staging-release--3-december-2026) · [PR #31 rollout](PROJECT_HISTORY.md#staging-deployment-invocation-hotfix--3-december-2026)

Deployment verification distinguishes four outcomes:

- **Availability** uses `/api/v1/health` and the public index. The endpoint remains a connectivity check.
- **Readiness** uses the private, read-only candidate schema check before changing active files. Apply migrations by the approved CLI procedure only.
- **Release identity** compares the frontend HTML marker and backend health stamp with the intended Git SHA under the gate and again after normal access returns.
- **Feature acceptance** preserves the queryless Open Library probe, with no cookies or redirects. The `OPEN_LIBRARY_EXPECTED_ACCESS_MODE` variable must match the build flag. Public mode returns 422 `validation_error`, tester-only mode returns 401 `unauthenticated`, and disabled mode returns 404 `not_found`. Follow the affected feature checklist with separately approved synthetic fixtures for authenticated flows such as session revocation, Library tracking and cover sharing. Routine deployment needs no standing test account. [Open Library access matrix](OPEN_LIBRARY_PUBLIC_ACCESS.md)

Apply migration 007 before deploying the custom-media API to any additional environment with Tier Lists enabled. Staging applied it for PR #21. Once users save custom cards, older code can omit those cards and discard their placements on Save. Use the backup and rollback procedure below to plan for any downgrade. [Custom Tier List media contract](TIER_LISTS_DESIGN.md#custom-media) · [Staging release record](PROJECT_HISTORY.md#tier-lists-custom-media-staging-release--29-november-2026)

List sharing requires migration 008 before deployment. Verify the target and private backup after release approval, then apply the migration and confirm that existing lists default to Private. Keep the same-origin shared routes available through the SPA fallback. [List sharing contract](DEVELOPMENT.md#list-sharing)

Public profiles require migration 009 before deploying the profile API and UI. After release approval, follow the target and backup checks below, then confirm existing accounts have Private visibility and no username. Verify the SPA fallback on a direct `/u/:username` URL and confirm public-profile API responses carry `Cache-Control: private, no-store`. [Public profiles contract](DEVELOPMENT.md#public-profiles)

Community discovery requires migration 010. The migration establishes a shared publication baseline for existing Public profiles and lists. Verify that visibility and current share tokens are preserved, direct `/community` URLs load through the SPA fallback, and discovery responses use `Cache-Control: private, no-store`. [Community contract](DEVELOPMENT.md#community-discovery)

Automatic Tier List covers require migration 011 before deploying with Tier Lists enabled. Include the InnoDB cover table in the private database backup. Ensure PHP zlib is available, the host accepts 1 MiB raw PNG request bodies, and the database packet limit leaves room for a 1 MiB BLOB plus statement overhead. Preserve the same-origin API headers and exclude cover responses from CDN caching. An enforced image CSP needs `blob:` for token-authenticated previews. [Cover limits and privacy](TIER_LISTS_DESIGN.md#automatic-covers)

### Custom Tier List cover activation

Keep the private `TIER_LIST_CUSTOM_COVERS_ENABLED` switch off until the owner separately approves custom uploads. The quota-aware release enforces the total PNG budget on automatic covers even with that switch off. The provisional pilot budgets are **64 MiB total PNG bytes** and **32 MiB custom PNG bytes within that total**. Account limits allow 50 Tier Lists and 50 active covers, of which up to 20 covers and 20 MiB may be custom. Each board has one cover of up to 1 MiB. Capacity is allocated first come, first served within those limits. Early users can consume the available shared space. Keep this pilot trade-off pending measured usage and owner approval. [Resource defaults](../backend/config/resource_limits.php)

The private settings `TIER_LIST_COVER_TOTAL_BYTES` and `TIER_LIST_COVER_CUSTOM_BYTES` use the defaults when unset. Each explicit value must be `0` or 1–15 decimal digits with no leading zero, sign, surrounding whitespace or unit. Empty values are invalid. The effective custom budget must be at most the effective total. Zero blocks growth in the corresponding budget. Set both to zero to block all growth. The deployment gate uses the runtime parser and rejects invalid settings before switching releases.

**Historical staging evidence, 3 December 2026.** The automatic-cover release verified CLI zlib, a database session packet ceiling of at least 2 MiB and a private filesystem check with a 512 MiB minimum. Migration 011 created an empty cover table. Staging accepted an exact 1 MiB synthetic PNG over authenticated HTTPS. A separate verified private archive was restored into a disposable MariaDB 11.8.9 instance. [Migration run](https://github.com/DarkGuardianMT/myfunlist/actions/runs/47135303543) · [HTTPS acceptance](https://github.com/DarkGuardianMT/myfunlist/actions/runs/47137057605) · [Restore record](PROJECT_HISTORY.md#ci-and-deployment-reliability-staging-release--3-december-2026)

**Current measurements are outstanding.** Confirm the actual subscription and version, enforced database quota, billable allocation, private disk capacity, current aggregate cover usage, backup size and retention, restore headroom and effective worker settings. Record `@@session.max_allowed_packet` on the application connection, and effective web-worker `memory_limit`, `post_max_size`, zlib and proxy or web-server raw PUT body ceilings. Under separate approval, verify a synthetic 1 MiB PNG through the staging HTTPS path and measure overlapping worker load. Published v6 Web figures vary by plan and cannot establish this account's capacity. [Hostinger plan limits](https://www.hostinger.com/support/6976044-parameters-and-limits-of-hosting-plans-in-hostinger/)

#### First deployment sequence

1. Verify current host capacity and compatibility with separately authorized read-only access. Reserve space for migration 013 to rebuild the cover table, as well as for the retained backup and isolated restore. With the reviewed candidate, run `php backend/bin/verify-schema.php --cover-prerequisites <verified-identity-file> <private-environment-directory>` against the independently pinned target. This checks effective budgets and reads `@@log_bin`, `@@session.binlog_format` and `@@session.sql_log_bin` when the server exposes it. Verify the effective web-worker connection as well. Active `STATEMENT` logging is incompatible with the cover write transactions at `READ COMMITTED`. `ROW` and `MIXED` are compatible with that isolation level. If session control is unavailable, the gate assumes logging follows the global setting. Stop on incompatibility or an inconclusive check. Verify the runtime database account has permission to lock the singleton row. On MySQL, `SELECT ... FOR UPDATE` requires `SELECT` and an additional table privilege such as `UPDATE`. [MySQL binary-log formats](https://dev.mysql.com/doc/refman/8.0/en/binary-log-setting.html) · [MariaDB error 1665](https://mariadb.com/docs/server/reference/error-codes/mariadb-error-codes-1600-to-1699/e1665) · [MySQL locking-read privileges](https://dev.mysql.com/doc/refman/8.0/en/innodb-locking-reads.html)
2. Obtain separate owner approval for the exact reviewed candidate, database maintenance, squash-merge and staging deployment. Confirm the access posture, recovery plan and maintenance window.
3. Create and verify a fresh private backup with its target identity, archive integrity, dump completion and table coverage, including the cover table. [Backup procedure](#database-backup-and-rollback)
4. Verify an isolated restore of that archive. Inspect the restored ledger, cover schema and aggregate cover count and raw PNG bytes by mode. Use the resulting size and timings to verify restore headroom.
5. Enter the approved maintenance window. Save and gate normal access, drain older web requests and other writers, and reverify target identity, ledger through 012 and baseline cover counts and raw PNG bytes by mode on the drained target. If writers changed the data beyond the approved recovery coverage, stop and obtain a fresh verified backup and isolated restore before proceeding.
6. Apply only the reviewed migration 013 with approved CLI credentials. Keep the write gate active. Use the partial migration procedure below if any step fails.
7. Run `php backend/bin/verify-schema.php <verified-identity-file> <private-environment-directory>` with the reviewed candidate. Check the full migration ledger, the stored byte expression, its covering index and the InnoDB quota row. Verify preserved cover counts and both raw and indexed PNG byte totals with the aggregate query below.
8. Restore the normal private staging access rules immediately before the authorized squash-merge so the deploy script captures the correct baseline. Keep registration restricted and limit traffic in this handoff. Squash-merge and deploy the reviewed candidate without intervening merges. The deployment script repeats the compatibility, config and schema checks before activation, then gates access and drains older workers again for the release switch. If the handoff is interrupted, stop and recheck usage and access before retrying. Older writers can bypass the global budget while they are still active.
9. Verify both release identities, HTTPS health, readiness and aggregate usage on the quota-aware release. Confirm automatic covers still use the total budget. Exercise approved synthetic cover checks where authorized. Use disposable fixtures for failure paths.
10. Keep custom uploads disabled until separately approved. Repeat the capacity and recovery checks as required by the activation decision.

#### Partial migration 013 recovery

Migration 013 has separate DDL and seed statements. Completed DDL may persist even when the migration ledger has no 013 entry. Keep the maintenance gate and writer drain active. Never rerun the whole migration blindly.

1. Reconfirm the independently pinned target identity, approved migration credentials and the verified pre-migration archive and isolated restore record. Confirm the baseline counts and raw PNG byte totals from the drained target. Keep the evidence private.
2. Inspect `schema_migrations` and the candidate status with `composer migrate:status`. Confirm the expected ledger through 012. If 013 is recorded while any of its requirements are incomplete, or if the ledger contains unexpected versions, stop for owner-approved recovery.
3. Inspect `SHOW CREATE TABLE tier_list_covers` and the cover table's column and index metadata. Check whether `tier_list_cover_quota` exists and inspect its definition, InnoDB engine, primary key, singleton constraint and rows if present. A valid byte column is unsigned `INT`, stored generated from `OCTET_LENGTH(png)` (equivalent `LENGTH(png)` metadata on a BLOB), with the visible ordered BTREE index on `(mode, png_bytes)`. The quota table must contain exactly `id = 1`.
4. Rehearse recovery on an isolated copy. Under the approved maintenance procedure, apply only the missing clauses or statements from the reviewed migration, in their original dependency order. For example, add just the index if the byte column already matches, or seed `id = 1` if the intact lock table is empty. Stop on a conflicting definition, unexpected row or data mismatch for a reviewed forward repair. Preserve all existing cover rows, PNG bytes and identifiers. Avoid dropping objects, overwriting data or restoring into the target as an automatic response.
5. Reinspect the complete schema and quota row. Compare counts and both byte totals below with the pre-migration baseline by cover mode. With an absent 013 ledger entry, an owner-authorized operator may record the exact version `013_add_tier_list_cover_quota` only after independently confirming every migration step and preserved totals. Run full readiness and recheck the ledger and totals before resuming the deployment sequence. If any check fails, keep the gate active and escalate.

```sql
SELECT mode, COUNT(*) AS covers,
       COALESCE(SUM(OCTET_LENGTH(png)), 0) AS raw_png_bytes,
       COALESCE(SUM(png_bytes), 0) AS indexed_png_bytes
FROM tier_list_covers GROUP BY mode;
```

#### Rollback

Prefer recovery on a quota-aware build with uploads disabled. Older revision-matching readers cannot expose a custom row. An older automatic writer can fail on a board occupied by a custom cover. Existing application SQL can coexist with the additive schema, while an older deployment verifier will reject the newer migration ledger. Plan any older-code rollback under the maintenance procedure and preserve the cover table and ledger. Do not remove schema objects or restore the active database as part of an application rollback. [Backup and recovery procedure](#database-backup-and-rollback)

#### Measurement and operating thresholds

With separately approved access to the verified host or a current isolated restore, capture the timestamp and aggregate results only. Example queries after migration 013 are below. On migration 012 use `SUM(OCTET_LENGTH(png))` during an approved low-load period or on the restore. Compare SQL allocation with the provider's billable allocation and use the verified host quota for the decision.

```sql
SELECT COUNT(*) AS accounts FROM users;
SELECT COUNT(*) AS accounts_with_covers
FROM (SELECT DISTINCT l.user_id FROM tier_lists l JOIN tier_list_covers c ON c.list_id = l.id) owners;
SELECT mode, COUNT(*) AS covers, COALESCE(SUM(png_bytes), 0) AS stored_bytes
FROM tier_list_covers GROUP BY mode;
SELECT COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) AS allocated_bytes
FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE';
```

- Record the baseline before activation, then check daily during the pilot and after any material traffic or configuration change. Track account and cover counts, total and custom bytes and growth rate. Verify the registration posture and forecast the intended cohort using the account limits and observed growth.
- Monitor the private PHP error log for `Tier List cover:` followed by `global_cover_capacity`, `cover_storage_failure`, `cover_quota_lock_timeout` or `cover_binlog_incompatible`. Each label can be logged once per minute per shared private session directory. Ensure all workers can write and lock files in that directory and the PHP error log has normal rotation. Logging is best effort, and the sampled events show occurrences rather than request counts. The messages contain only the fixed labels.
- **45 MiB total** triggers a growth review. **54 MiB total** triggers priority review of forecast, backup size and restore headroom. Monitor the custom budget separately. At the applicable hard limit, new growth receives a capacity error. Stored covers, reset, deletion, and replacements that do not increase an exceeded budget remain available. Automatic previews fall back to the existing collage or placeholder. The editor suppresses repeated automatic attempts in the current view session for five minutes after a global capacity response.
- Treat projected database allocation below **70% of the verified quota** and the projected restore input below **75% of the verified applicable import or restore limit** as conservative planning thresholds. Include existing allocation, non-cover growth, InnoDB overhead, retained archives, the next backup and peak restore workspace. Hex-encoded PNG values can use roughly twice their binary size before compression. Obtain a fresh verified backup and an isolated restore under the applicable limits before first activation.
- Raise budgets only with owner approval, sustained measurements and a verified recovery path at the new projection. Lower budgets or pause custom uploads when growth threatens the measured margin, backups miss retention or recovery objectives, or storage errors persist. A lower budget preserves existing rows. Record the change and recalculate warning and priority levels for the new budget.

#### Disable custom uploads and verify removal

After separate authorization, set `TIER_LIST_CUSTOM_COVERS_ENABLED=false` and refresh the relevant workers. Leave Tier Lists enabled. Using approved synthetic fixtures, confirm the owner can still read a saved custom cover, that **Remove custom cover** offers reset, and that custom PUT returns 405. A second account, a guest, and valid Public and Unlisted share tokens must still have no access to the custom reference or bytes. With the uploader's daily quota exhausted, verify owner reset succeeds and removes the old reference. Check automatic regeneration or the safe fallback if the global budget is full. Verify no stale automatic upload can replace a newer saved custom cover.

Android Motion Photos, large phone images, compression quality and slow mobile uploads remain deferred. Physical-device and screen-reader acceptance, the backup retention and privacy policy for uploaded images, and moderation for any future public custom covers also remain open.

#### Operator-assisted removal

1. Use a private case record with the owner's explicit authorization, the operator and reason, and the exact environment, account, board and active cover reference. Keep the image, original complaint material, tokens and account credentials out of operational logs.
2. Verify the database identity and the exact board and custom reference from metadata only. Use a narrowly authorized transaction and the same lock order as cover uploads. Lock the owner row, then the owned board row, and match the cover row on board ID, the authorized cover reference and custom mode.
3. If the reference has changed or any identity differs, roll back and revalidate the case. Delete only the matched custom row, advance the locked board revision, and preserve the board's editorial timestamp. Verify one row changed for each operation before committing. The next owner visit can generate its automatic cover.
4. Confirm the specific removed reference is absent and record the time, operation result and any backup retention implications in the restricted case record. Handle retained private backups under the existing retention policy and revisit the removal record if a backup is restored.

## Layout and prerequisites

- Serve the output of `npm run build` at the root of one HTTPS origin, planned as `https://myfunlist.app`. Route `/api/*` on that same origin to `backend/public/index.php`; the current API lives under `/api/v1/*`. No separate API host or CORS configuration is needed.
- The web server must serve real `/assets/*` files directly and return the built `index.html` for frontend routes such as `/discover`, `/library`, `/lists/123`, `/profile`, `/u/example`, `/login`, and `/register`. Match `/api/*` before the SPA fallback: API misses must remain JSON 404/405 responses from PHP, never HTML. Reject access to other backend paths and to hidden files.
- Only `backend/public` may be PHP web-facing. Keep `backend/.env`, `src`, `config`, `database`, `vendor`, tests, Composer files, logs, backups, recovery files, and session files outside the public document root. The physical frontend directory and PHP entry path depend on hosting; verify the resulting URL behavior before release.
- Use PHP 8.2+ with `curl`, `pdo_mysql`, and installed Composer dependencies, plus MySQL 8.0.16+ or a compatible MariaDB version. Install dependencies from the lockfile with `composer install --no-dev --optimize-autoloader` in `backend/`. Never expose Composer or migration commands over HTTP.

## Configuration

Open Library public access uses only private backend `OPEN_LIBRARY_PUBLIC_ACCESS_ENABLED=true`, disabled by default. When absent or anything except the exact string `true`, the enabled pilot retains tester-only access through private `OPEN_LIBRARY_TESTER_USER_IDS`. Log in normally, read your own `data.user.id` from authenticated `GET /api/v1/profile`, and use that exact numeric ID in private configuration. Multiple testers use comma-separated IDs without spaces (maximum 20; each 1–20 digits without a leading zero). Never use emails, passwords, browser flags, headers or query IDs as authorization, or commit the actual allowlist. Missing/malformed/nonmatching lists deny tester access. Public mode ignores this list and does not start/read a session.

Keep public access off until separately approved and the [private release gates](OPEN_LIBRARY_PUBLIC_ACCESS.md#required-private-release-record) pass. A disabled main pilot always returns 404 before sessions/storage/providers, regardless of public access. An enabled tester-only pilot returns anonymous 401/non-tester 403 before coordination. An enabled public pilot permits any visitor through the unchanged IP admission, shared cache/budget and provider safeguards. Google Books and other account/security contracts remain unchanged. In-flight calls can finish after any switch change; immediate stop requires worker quiescence.

Before wider enablement, verify registration and use-case suitability, effective web-worker settings, shared database readiness, real client IP and emergency operator access in the private release record. Use historical results for reference and verify current settings for the target environment. [Prior releases and verification](PROJECT_HISTORY.md)

Set backend values through private server environment or an unreadable-from-web `backend/.env` based on `backend/.env.example`:

| Variable | Production requirement |
| --- | --- |
| `APP_ENV` | `production` for real staging and production |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Correct environment-specific database; verify target before migrations |
| `TMDB_API_TOKEN`, `RAWG_API_KEY` | Server-side discovery and Library resolution |
| `NL_CINEMA_CACHE_DIRECTORY` | Leave empty until the [Netherlands cinema pilot](#netherlands-cinema-pilot) is approved and its private shared directory is verified |
| `TIER_LIST_CUSTOM_COVERS_ENABLED` | Default false. Enables owner custom uploads when backend Tier Lists are enabled. Owners can remove existing custom covers with uploads paused. |
| `TIER_LIST_COVER_TOTAL_BYTES`, `TIER_LIST_COVER_CUSTOM_BYTES` | Pilot defaults are 67108864 and 33554432 bytes when unset. Explicit values must follow the [cover budget contract](#custom-tier-list-cover-activation). Verify storage and recovery headroom before changing them. |
| `GOOGLE_BOOKS_API_KEY` | Optional server-side Library resolution key |
| `RATE_LIMIT_SECRET` | Unique random backend-only value of at least 32 characters; keep stable across PHP workers and deployments |
| `SESSION_SAVE_PATH` | Absolute path to a private, persistent, PHP-writable session directory outside the web root |
| `OPEN_LIBRARY_PILOT_ENABLED` | Exact `true` enables the route; all other values return 404 before I/O |
| `OPEN_LIBRARY_PUBLIC_ACCESS_ENABLED` | Default false; exact `true` permits anonymous and any authenticated read-only discovery when the main pilot is enabled |
| `OPEN_LIBRARY_TESTER_USER_IDS` | Private allowlist required only when enabled and not public |
| `OPEN_LIBRARY_SHARED_BUDGET_CONFIRMED`, `OPEN_LIBRARY_USER_AGENT` | Existing shared authoritative MySQL assertion and MyFunList/contact identification; preserve values and verify effective web settings |

The frontend `.env.example` contains optional `VITE_GOOGLE_BOOKS_API_KEY` and disabled-by-default `VITE_OPEN_LIBRARY_DISCOVER_ENABLED=false`. Every `VITE_` value is browser-visible. Restrict a production Google Books browser key to the deployed web origin/referrer and **Google Books API only**, where provider controls allow it. Google Books search is browser-side and outside the PHP rate limiter. Never put TMDb, RAWG, database, rate-limit, or session secrets in frontend variables. Keep all `.env` files and build output out of Git.

In Discover, Open Library is the default Books provider when the frontend gate is on. Google Books is the default when the gate is off. Explicit provider selection takes precedence. Pilot 401/403 explain restricted access without global logout. Enabling public discovery through the private switch requires separate approval and the release checks for the target environment. [Access and rollout](OPEN_LIBRARY_PUBLIC_ACCESS.md) · [Discover provider defaults](DISCOVER_PROVIDER_STATE.md)

To roll back to testers, set private public access false, refresh workers, set expected mode `tester-only` and require anonymous 401/non-tester 403. For an emergency stop, disable the main pilot and public switch, refresh workers and require health 200/pilot 404. Then use an approved rollback PR/deployment to pair the frontend flag false with expected mode `disabled`. This build defaults to Google Books. Never reset MySQL state, clear a reservation or rotate the stable secret during rollback. [Worker and rollback details](OPEN_LIBRARY_PUBLIC_ACCESS.md#rollback)

PHP sessions use an HttpOnly, SameSite=Lax, Path=/, host-only `__Host-myfunlist_session` cookie with Secure in production. Local development on HTTP loopback uses a separate non-Secure cookie. Login and password changes rotate the session ID and CSRF token. Logout destroys the session and expires the cookie. Completing signup leaves the caller's session intact. Ensure `SESSION_SAVE_PATH` exists, is writable by every PHP worker, survives requests/restarts, and is not shared with a public file server. The app does not use browser localStorage for authentication.

The `004_create_rate_limit_counters` migration supplies durable login, registration, discovery, import, and password-change counters. The application uses server-observed `REMOTE_ADDR` and never trusts `X-Forwarded-For` automatically. In staging, verify whether `REMOTE_ADDR` is the real client address. If a reverse proxy hides it, arrange a deliberate trusted-proxy configuration at the host before relying on per-client IP limits. A missing secret or counter storage failure makes protected requests return a generic 503; blocked requests return 429 and `Retry-After`.

Migration `005_create_open_library_state` adds only the isolated Open Library coordination table. Apply it through the deliberate backup/migration procedure before any separately approved activation; runtime needs SELECT/UPDATE on this table. Disabled code remains safe without this migration and still returns 404 before database access. All workers must share the same authoritative InnoDB database; there is no automatic file-state import or expired-reservation recovery. See [migration, worker quiescence and remaining host gates](OPEN_LIBRARY_MYSQL_BUDGET.md). Do not mix old file-backed and new database-backed workers while enabled. Historical diagnostic packages are not an installation requirement.

## Netherlands cinema pilot

Leave `NL_CINEMA_CACHE_DIRECTORY` empty by default. After approval, set it to an existing absolute path outside every web root, dedicated to this app and environment. Verify every PHP worker can read, write, lock and atomically replace files in that same private directory across requests and releases. Keep it separate from session storage. If workers cannot share one filesystem with those guarantees, leave the pilot disabled. It adds no database migration and uses existing TMDB provider admission for each refresh. Verify the credential budget and permitted use before enabling. [Now Playing API](https://developer.themoviedb.org/reference/movie-now-playing-list) · [TMDB attribution and terms](https://developer.themoviedb.org/docs/faq)

The first request refreshes one snapshot when it is missing or 24 hours old. Parallel readers use the previous snapshot up to its 48-hour age limit. Provider-wide admission denials and upstream failures wait at least 15 minutes or the longer provider `Retry-After`. Guest-only and requester-specific admission denials leave the snapshot eligible for other requesters. The refresh path allows six attempts per minute per observed IP through the existing counters. Cached reads do not use that budget. Without a usable snapshot, Home hides the preview and Discover still supports search. To switch off the pilot, unset the directory and refresh workers. The endpoint returns 404 and the browser's in-memory snapshot expires within five minutes on subsequent navigation.

Monitor the private PHP log for fixed `Netherlands cinema cache:` labels. Invalid cache data requires private inspection. An out-of-range provider deadline or abrupt worker termination can leave automatic refresh paused. The previous snapshot still expires at 48 hours. A persistent collection 503 without `Retry-After` can indicate a pause or storage failure. Disable the pilot and quiesce refresh workers before inspecting the private cache. After owner approval, preserve the paused state for diagnosis and remove only the snapshot state file once storage is healthy and the provider deadline is known to have passed, the provider confirms requests may resume, or independent evidence shows no upstream request started. Keep the directory and its separate lock file in place.

## Account Recovery mail

Account Recovery, Resend delivery and scheduled runs are separately opt-in. Before activation, verify the deployed release and migration 014, the canonical app origin over HTTPS, and sender domain verification in Resend. Disable open and click tracking for the sending domain so Resend leaves authentication links intact. Use a sending-only API key restricted to that domain, and keep it in the private backend environment. Use the isolated test procedure for domain-free testing. [Resend API keys](https://resend.com/docs/dashboard/api-keys/introduction) · [Resend tracking controls](https://resend.com/docs/dashboard/domains/tracking) · [Isolated test procedure](DEVELOPMENT.md#account-recovery-and-email-verification)

| Private setting | Purpose |
| --- | --- |
| `ACCOUNT_MAIL_FROM` | One mailbox on the verified domain. MyFunList supplies the display name. |
| `ACCOUNT_MAIL_ORIGIN` | Canonical app origin, for example `https://app.example.test`. An explicit port is allowed. Omit the trailing slash, path, query, fragment and credentials. |
| `RESEND_API_KEY` | Backend-only sending key. Restrict access to the private config and use separate keys per environment. |
| `ACCOUNT_MAIL_RESEND_TEST_RECIPIENT` | Leave empty outside isolated manual testing. |
| `ACCOUNT_RECOVERY_ENABLED`, `ACCOUNT_MAIL_ENABLED` | Both must be exactly `true` for the worker to drain recovery jobs. The recovery UI also needs `VITE_ACCOUNT_RECOVERY_ENABLED=true` in the matching frontend build. |
| `EMAIL_SIGNUP_ENABLED` | Exact `true` with `ACCOUNT_MAIL_ENABLED=true` enables signup endpoints and lets the same worker send signup links. The matching frontend build uses `VITE_EMAIL_SIGNUP_ENABLED=true`. |
| `ACCOUNT_MAIL_SCHEDULE_ENABLED` | Additionally required for the `--scheduled` invocation. Leave off until the manual worker is verified. |

Use the release's PHP 8.2+ CLI with cURL, PDO MySQL and a trusted CA bundle. `php backend/bin/account-mail.php --check-config` validates the worker configuration with the switches off and makes no database or provider requests. Verify key and sender acceptance with a controlled delivery test. A manual run processes up to 20 due jobs, and a scheduled run uses the same worker. The worker commits token issuance, quota consumption and queue removal before calling Resend over HTTPS. A transport failure stops the batch and leaves later jobs for the next run. The attempted job is never replayed, and any issued link remains usable until expiry in case the request reached Resend.

After separate approval to schedule on staging, save this launcher as `$HOME/.myfunlist-run-account-mail.sh` under the deployment service user's private home. Replace `/path/to/php` with the release's CLI PHP path. Both cron and manual runs must use the same home and launcher. The shared deployment lock prevents concurrent activation. The state check under that lock also blocks a failed or interrupted rollout that left its activation state behind.

```sh
#!/bin/sh
set -eu
umask 077

exec 8>>"$HOME/.myfunlist-deploy.lock"
/usr/bin/flock -s -n -E 75 8 || { status=$?; echo 'Account mail skipped: deployment lock unavailable.' >&2; exit "$status"; }
state="$HOME/myfunlist-deployment-active"
if [ -e "$state" ] || [ -L "$state" ]; then
    echo 'Account mail blocked: staging deployment state needs operator review.' >&2
    exit 1
fi

exec 9>>"$HOME/.myfunlist-account-mail.lock"
/usr/bin/flock -n -E 75 9 || { status=$?; echo 'Account mail skipped: worker lock unavailable.' >&2; exit "$status"; }
status=0
/usr/bin/timeout -k 5s 45s /path/to/php "$HOME/myfunlist-stage/backend/bin/account-mail.php" "$@" || status=$?
case "$status" in
    124|137) echo 'Account mail stopped by the runtime deadline.' >&2 ;;
esac
exit "$status"
```

Run the launcher without arguments for a manual batch. For scheduled delivery, pre-create the private log, configure rotation and monitor reported failures and repeated lock contention.

```cron
* * * * * /bin/sh "$HOME/.myfunlist-run-account-mail.sh" --scheduled >> "$HOME/myfunlist-account-mail.log" 2>&1
```

Batch output reports counts accepted by Resend, failed and skipped. Acceptance precedes inbox delivery or a bounce result. Exit `0` means the run completed or a switch was off. Exit `1` signals a blocked deployment state or a worker, configuration or send failure. Exit `2` signals incorrect invocation. Exit `75` reports a busy lock and the next cron tick can try again. The launcher signals the worker at 45 seconds and forces termination five seconds later if necessary, with exit `124` or `137` and a diagnostic. A job already committed before termination follows the same no-replay rule. Send diagnostics expose fixed categories, an HTTP status or a numeric cURL error code. Use the Resend dashboard privately to investigate delivery events. Keep addresses, message bodies, links and raw provider responses out of logs and reports.

Staging deployment takes its exclusive lock without waiting. If a mail worker holds it, retry the deployment after the batch finishes or pause cron and drain the worker before retrying. Before any migration rollout or restore drill, disable the cron entry and let the existing worker drain. Keep manual runs paused until operator verification is complete. If the launcher reports unresolved deployment state, follow the [interrupted rollout recovery procedure](#database-backup-and-rollback) before resuming mail.

To pause delivery, disable the schedule and delivery switches, disable the cron entry and let any in-flight worker finish under the lock. Disable the recovery backend switch as well to stop new recovery requests. A rollback to a release before the worker exists requires removing its cron entry. Keep the applied migrations in place.

### Email-first registration

Leave `EMAIL_SIGNUP_ENABLED` and `VITE_EMAIL_SIGNUP_ENABLED` off until the owner approves activation after verifying delivery. Use the existing Resend worker and launcher. After separate approval, a delivery smoke test can use the restriction to one controlled inbox and the test sender on the disposable loopback database with scheduling off. Use the existing restricted-mode instructions and verify inbox receipt and successful explicit completion. A verified sender domain, deployed migration 015 and compatible web/CLI configuration are required before public activation. Confirm provider limits can accommodate the 60 daily mail attempts and leave tracking disabled. [Mail test setup](DEVELOPMENT.md#account-recovery-and-email-verification) · [Migration 015 rollout](STAGING_ADDITIVE_MIGRATIONS.md)

Before opening signup to the public, verify that `REMOTE_ADDR` contains the real client IP. Clients that appear under the same IP share one request limit. Verify that the every-minute launcher above runs successfully with `ACCOUNT_MAIL_SCHEDULE_ENABLED=true`. Queued signup requests expire after 15 minutes.

To pause signup, set its backend flag false, refresh workers and verify both signup endpoints return 404. Keep the existing login path available and include the false frontend flag in the matching build. Use the deployment lock to drain any in-flight mail batch if an immediate pause is required. Recovery can continue on its own flags.

## Database, backup, and rollback

The application runtime DB account should have only data permissions it needs, including writes to `rate_limit_counters`. Use separate, temporarily authorized DDL credentials for CLI migrations where practical. Do not place credentials in commands, source files, or Git.

Take a fresh verified database backup before migrations, first activation, and changes with material data or recovery risk. Routine frontend-only updates use the retained application release and need no new database restore drill.

1. Confirm `APP_ENV`, the target database and its independently verified identity. When a migration requires a stable data snapshot, coordinate the maintenance gate and drain before capturing it. Use a protected native client defaults file and a transactional InnoDB dump with `mariadb-dump --single-transaction --quick --skip-lock-tables`. Keep the archive and verified identity in a private directory outside the web root. Check the gzip stream, SHA-256, native completion marker and table coverage. Preserve private environment/configuration separately.
2. Verify recovery by loading the dump into an empty isolated MariaDB instance. PR #29 kept its dump on the staging host and started disposable MariaDB 11.8.9 with a private data directory, a dedicated Unix socket and `--skip-networking`. It verified the server's data directory and disabled networking before restoring. Hostinger needed the matching public bootstrap SQL from the official MariaDB 11.8.9 image for private initialization. Verify the restored migration ledger, table coverage, original schema and representative records, then stop the disposable process and remove its scratch directory. Keep only the private verified archive and release record. Never point a restore drill at the active database. [PR #29 staging release](PROJECT_HISTORY.md#account-and-library-reliability-staging-release--3-december-2026)
3. Use the reviewed candidate with private staging configuration to run `composer migrate:status`, then apply only the approved migrations with the intended CLI credentials. Recheck the ledger, affected definitions and preserved data before activation. Stop on partial DDL, an unexpected ledger or failed verification. The normal deployment workflow only reads schema metadata.

`composer test` resets the local `myfunlist_test` schema. Its database tests require explicit `APP_ENV=testing`, the exact `myfunlist_test` name, and a loopback DB host before connecting. Never run test/reset commands with production configuration.

### Application recovery

- The deployment script can restore the retained previous checkout, dependencies, release marker and index if activation fails while the gate is active and the migration files are identical across the two releases. It verifies availability and Open Library before removing the gate. The database is never rolled back by the script.
- For an interrupted rollout, check the Actions run and acquire the same server lock at `~/.myfunlist-deploy.lock` before making changes. Inspect `~/myfunlist-deployment-active` for the previous/candidate SHAs, run identifier, original access rules, application files and the `activating` and `published` markers. Compare the live index, release stamp and checkout with the recorded versions. If activation never started, restore the saved access rules only if the installed rules still match that release's gate. If activation started, verify schema and data compatibility before restoring prior files or finishing the candidate. Verify identity, health and Open Library over HTTPS before lifting the gate. Keep the saved original access rules and leave independently changed rules alone until inspected.
- Once public writes may have resumed, inspect current data and compatibility before any rollback. If migrations are incompatible, prefer a forward repair. Actual database recovery requires owner approval, paused writes and a deliberate data-loss and compatibility assessment using the verified backup. Archive the interrupted state privately after a verified recovery before retrying. `~/myfunlist-previous-release` holds the prior successful application snapshot.

## HTTPS, headers, and logs

HTTPS is mandatory for real staging and production. Verify the certificate, redirects, no mixed content, and Secure-cookie transport on the actual host. Local HTTP build preview does not validate TLS. Set `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, and frame protection such as `X-Frame-Options: DENY` at the HTTPS web server. Enable HSTS only after HTTPS and redirects work for the intended host; never apply it to local development or add `includeSubDomains` without validating every subdomain.

Stage a **Content-Security-Policy-Report-Only** policy, inspect browser violations, then enforce a tested policy. The frontend connects to its own `/api/v1` and `https://www.googleapis.com` for Books. TMDb artwork uses `https://image.tmdb.org`; Books cover links are HTTPS provider URLs; RAWG artwork is a provider-supplied HTTPS URL and may use additional image hosts. Local SVG/assets are same-origin. A starting report-only shape is `default-src 'self'; base-uri 'self'; object-src 'none'; frame-ancestors 'none'; form-action 'self'; script-src 'self'; style-src 'self'; connect-src 'self' https://www.googleapis.com; img-src 'self' https: data:`. Narrow image hosts only after observing real search and Library pages; verify Light/Dark, images, and all four providers before enforcing. Report-only `frame-ancestors` does not enforce frame protection, so retain the separate frame header until an enforced CSP does.

PHP disables displayed errors and returns generic JSON for unexpected failures. Keep PHP error logs private and monitor 500/503 responses, database/rate-limit storage errors, and provider failure categories. Provider logs include only source/media type and status, never request URLs or keys. Do not log passwords, password hashes, CSRF tokens, session IDs, provider credentials, rate-limit secret, or raw auth bodies. Confirm host-level logs and backups stay outside the web root.

## Local production-build check

Run `npm run build`, then `npm run preview -- --host 127.0.0.1 --port 4173 --strictPort`. Open `/`, `/discover`, `/library`, `/lists/123`, and `/profile` directly or refresh each URL; confirm the built HTML and `/assets/*` load. Inspect Network: frontend API requests should be relative `/api/v1/*`. `vite preview` is only a static frontend and SPA fallback check: it does **not** route `/api` to PHP, so API, session, and combined routing behavior must be checked in real staging. Do not interpret an HTML response from `/api` in preview as a working API. This check does not replace `npm run dev:full` for local feature work.

### Local visual checklist

- [ ] At about 1440px: Home, Discover, Library, Lists, Profile, and Light/Dark theme.
- [ ] At about 390px: compact top header; five-item bottom nav; anonymous Login and authenticated Profile item; Discover, Library, Lists/detail, Profile; bottom controls unobstructed; Light/Dark.
- [ ] Quickly inspect 360px, 320px, and 768px widths for clipping or covered controls.

## Real private staging checklist

- [ ] **Infrastructure:** HTTPS/certificate and intended host; frontend assets and direct-route SPA fallback; `/api/v1` reaches PHP and API errors stay JSON; only `backend/public` exposed; private backend secrets, logs, and persistent writable session path; correct production database.
- [ ] **Security:** Secure/HttpOnly/SameSite/host-only cookie; no secret or stack-trace exposure; 429 limiter and 503 storage behavior; determine actual `REMOTE_ADDR` behind host proxy; security headers and tested CSP; restricted Google Books browser key.
- [ ] **Database:** backup captured; target and migration status checked; migrations applied and rechecked; Library/List data survives F5 and worker restart; isolated restore drill succeeds.
- [ ] **Application:** login, logout, Profile edit, password change, and the expected email signup state for this release. Verify searches, Library and Lists edits, persistence after refresh, and account isolation.
- [ ] **Operations:** private server logs capture safe 500/503 and provider failure categories; test provider unavailability; verify backup location, access, and restore record.

## Resource protection release verification

Before approving activation, review sanitized aggregate account sizes and counts against the [limits](../backend/config/resource_limits.php). Include Library entries, lists, memberships, boards, cover counts and PNG bytes. Record only threshold/distribution summaries. Confirm growth handling for accounts already above a limit. No cleanup or data changes are required.

Confirm the active credential or project allowances, reset windows, and other users of each quota privately. The application defaults are short-term safeguards. TMDb describes approximate traffic limits, RAWG publishes monthly plan tiers, and Google Books identifies usage by project or key. The deployed plan and billing/reset windows were not independently verified. Check whether browser Google Books usage shares the backend project's quota. Choose any longer-window limits after that evidence is available. [TMDb](https://developer.themoviedb.org/docs/rate-limiting) · [RAWG](https://rawg.io/apidocs) · [Google Books](https://developers.google.com/books/docs/v1/using)

With separate approval, verify PHP-observed client IP from two known egress networks through the normal staging path, including forwarding-header stability, and check worker limits, session handling and Open Library contention. Keep forwarded headers untrusted in the application and resolve proxy address restoration with the host if needed. Record sanitized findings and keep the existing Open Library recovery procedure. [Client-IP check](OPEN_LIBRARY_PUBLIC_ACCESS.md#required-private-release-record) · [Reservation recovery](OPEN_LIBRARY_MYSQL_BUDGET.md#failure-and-recovery-behavior)

### Evidence and access

| Preflight | Evidence to record | Access or approval |
| --- | --- | --- |
| Credential quotas | For each active TMDb, RAWG and Google Books credential or project, record the plan, allowance, measurement and reset window, and other consumers. Check browser/server Google Books project overlap. Size caps against the tightest applicable allowance. Keep account identifiers and keys private. | Owner access to provider account dashboards or provider support. |
| Existing account sizes | Using the verified target or a current isolated restore, tally accounts at and above each configured limit and record maxima for Library entries, Custom Lists, total memberships, boards, cover count and stored PNG bytes. Use grouped counts by owner internally and publish only aggregate values. Check growth and retained non-growth operations for affected accounts before approval. | Separately approved read-only database access or an approved isolated restore. |
| Hostinger network and workers | Compare PHP-observed client identities from two known independent networks through the normal staging path. Verify spoofed forwarding headers do not change those identities. Record only match/stability outcomes. Confirm PHP worker and database connection ceilings, cold request overlap, session locking and Open Library contention. A shared proxy address needs host-side resolution before wider testing. | Separate approval for live staging checks and owner or host access to private operational observations. |

## Public release checklist

- [ ] All private staging checks pass on the exact intended commit and configuration; complete the local visual checklist.
- [ ] Take final production DB backup, verify target and migration status, deploy that tested commit/build, apply pending migrations, and recheck status.
- [ ] Verify production environment, HTTPS, health, auth, searches, and persistence; then open registration and monitor private logs.

Locally verified code/build behavior and real-host checks must be reported separately. DNS, TLS, secure-cookie delivery, reverse-proxy client IP, host permissions/session persistence, backups, and restore infrastructure remain staging checks until exercised on a real host.
