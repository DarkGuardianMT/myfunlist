# MyFunList development guide

Start with the [README](../README.md#getting-started) for prerequisites and basic setup.
This guide covers local configuration, verification, and the current API contracts.
Production configuration, routing, backups, and release checks belong in the [deployment guide](DEPLOYMENT.md).

## Local configuration

Copy `backend/.env.example` to `backend/.env` and use local database credentials.
Keep `APP_ENV=development` for normal local work. Start MySQL/MariaDB manually and create an empty `myfunlist` database before migrations.
PHP and Composer must be on your terminal's PATH. XAMPP can supply PHP and MariaDB on Windows; Apache is optional.
Composer needs PHP's ZIP extension or an archive extractor; XAMPP includes `php_zip`, but it may need enabling for CLI use.

Set `RATE_LIMIT_SECRET` to a unique random value of at least 32 characters. Generate it locally:

```sh
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

Store the generated value only in the ignored backend configuration. Never commit or share it.

| Variable | Local use |
| --- | --- |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Local MySQL/MariaDB connection |
| `RATE_LIMIT_SECRET` | Stable backend-only secret (at least 32 characters) for shared rate limits and the pilot's HMAC client identifiers; no pilot fallback secret |
| `TMDB_API_TOKEN` | Backend movie/TV discovery, Library metadata resolution, and public Media Detail resolution |
| `RAWG_API_KEY` | Backend game discovery, Library metadata resolution, and public Media Detail resolution |
| `IGDB_ENABLED`, `IGDB_TESTER_USER_IDS` | [Restricted IGDB reads and saves](#igdb-games-pilot). Off by default. Allow up to 20 exact numeric account IDs separated by commas without spaces. Empty or malformed lists admit nobody. |
| `IGDB_CLIENT_ID`, `IGDB_CLIENT_SECRET`, `IGDB_STATE_DIRECTORY` | Server-only confidential Twitch application and dedicated private shared directory. Leave blank until approved. |
| `IGDB_PUBLIC_DISPLAY_ENABLED` | Default off. Only with IGDB enabled and separate display approval may shared lists, profiles and Community show IGDB metadata and covers. |
| `GOOGLE_BOOKS_API_KEY` | Optional backend key for book Library metadata resolution and public Media Detail resolution |
| `SESSION_SAVE_PATH` | Optional private PHP-writable session directory; local HTTP defaults to `backend/var/sessions` |
| `OPEN_LIBRARY_PILOT_ENABLED` | Disabled unless exactly `true`; read-only discovery route, 404 before session/database/provider I/O when disabled |
| `OPEN_LIBRARY_PUBLIC_ACCESS_ENABLED` | Disabled unless exactly `true`; allows anonymous and any authenticated discovery only when the main pilot is enabled. Missing/invalid values preserve tester-only authorization. No session or allowlist needed in public mode. |
| `OPEN_LIBRARY_TESTER_USER_IDS` | Private allowlist for tester-only mode: at most 20 exact account IDs, comma-separated without spaces; empty/malformed denies all accounts. Uses existing sessions, never passwords or bearer tokens. Ignored in public mode. |
| `OPEN_LIBRARY_SHARED_BUDGET_CONFIRMED`, `OPEN_LIBRARY_USER_AGENT` | Backend-only assertion that all workers share the authoritative MySQL budget, plus application/contact identification; requires migration 005 and the [current MySQL activation requirements](OPEN_LIBRARY_MYSQL_BUDGET.md#migration-and-activation-requirements) before configuring |

Google Books discovery runs in the browser and works locally without a key, subject to provider quotas.
Optionally copy the root `.env.example` to `.env` and set `VITE_GOOGLE_BOOKS_API_KEY`.
Every `VITE_` value is visible in the browser bundle. Restrict a production Books browser key to the site and Books API.
Never put TMDB, RAWG, database, rate-limit, or session secrets in frontend variables.

All real `.env` files, dependencies, build output, sessions, database exports, and backups must stay out of Git.
Sample configuration contains placeholders only. Keep credentials out of command arguments and logs.

### Dependencies and migrations

Run `npm ci` from the repository root. From `backend/`, run:

```sh
composer install
composer migrate:status
composer migrate
```

Verify the configured database before migrating; local setup must not target production.
Migrations are CLI-only. Rerunning them skips applied versions.
DDL cannot be reliably rolled back: if a migration fails, inspect the target database before retrying.
For deployed environments, follow the backup and migration procedure in [Deployment](DEPLOYMENT.md#database-backup-and-rollback).

### Development servers

Run `npm run dev:full` from the repository root to start Vite and PHP together. Ctrl+C stops both.
Vite proxies `/api` to `http://127.0.0.1:8080`, keeping browser requests on one origin.

| Root command | Purpose |
| --- | --- |
| `npm run dev` | Start Vite only |
| `npm run dev:backend` | Check port 8080, then start the PHP API on loopback |
| `npm run dev:full` | Start both development servers |
| `npm test` | Run the frontend test suite |
| `npm run build` | Build the frontend into `dist/` |
| `npm run preview` | Preview the built frontend without an API proxy |

You can also start PHP from `backend/` with `php -S 127.0.0.1:8080 -t public public/index.php`.
If using an Apache virtual host instead, set its document root to `backend/public` and set
`VITE_API_PROXY_TARGET` in the root `.env` to that host. Only `backend/public` may be web-facing.
`npm run preview` does not test API routing or authentication; see the [production-build check](DEPLOYMENT.md#local-production-build-check).

## Navigation and Lists hub

The logo opens Home. The desktop navigation contains Discover, Library, Lists and Community. Mobile places Home first in the five-item bottom bar. The header carries the theme switch and account access at every width. Signed-out desktop visitors have direct Login and Register links, and mobile visitors have both in the account disclosure.

Lists opens My Lists with Custom Lists at `/lists`. When `VITE_TIER_LISTS_ENABLED=true`, the Tier Lists tab links to the existing `/tier-lists` overview. These are native links with a current-page indicator and browser history. The primary Lists link stays active on private Custom List details and Tier List overview, create and editor routes. With the flag disabled, the Tier Lists tab is hidden and private Tier List URLs redirect to `/lists`. Public share URLs retain their existing handling. [Tier Lists frontend integration](TIER_LISTS_DESIGN.md#phase-5-authenticated-frontend-integration)

## Verification

Choose checks by risk under the [working rules](../AGENTS.md#verification). For an isolated frontend change, target the relevant Node test file, for example `node --test tests/apiClient.test.js`. The [PR workflow](../.github/workflows/verify-pr.yml) chooses broader jobs from the merge diff.

From the repository root, select the relevant commands:

```sh
npm test
npm run build
php backend/tests/database_safety.php
composer --working-dir=backend run test:providers
composer --working-dir=backend run test:api
```

These commands do not modify databases or contact live providers. Provider tests cover HTTP error mapping/protections, discovery, and detail normalization. API tests cover routing, public detail responses, and the real bootstrap/middleware/limiter pipeline with provider and counter-storage doubles; the latter accepts only counter SQL and rejects application-table access. The separate guarded MySQL rate-limit suite remains necessary to verify actual database persistence and concurrent workers.
Run `composer validate --strict` from `backend/` to check the backend package configuration.

The provider suite runs Open Library adapter/cache/admission and transaction-failure tests with PDO and HTTP doubles; no running database or live provider is needed. The separate `composer --working-dir=backend run test:open-library-mysql` command requires the isolated database safeguards below and applies migrations only to `myfunlist_test`. It tests real concurrent processes, migration compatibility and crash/rollback behavior with synthetic HTTP. It is also included in guarded `composer test`. A missing database is a failure, not a simulated concurrency pass. See [the MySQL architecture and validation report](OPEN_LIBRARY_MYSQL_BUDGET.md). Keep the real pilot disabled. The PHP-only PR job uses the database-independent provider/API suites. The guarded database PR job runs the full Composer suite, including the MySQL Open Library checks.

The Discover view uses the existing `GET /api/v1/pilot/open-library/search` contract. `VITE_OPEN_LIBRARY_DISCOVER_ENABLED` is absent/false by default; the blocked view sends no pilot requests. Books defaults to Open Library when this flag is true and to Google Books otherwise. Explicit provider URLs take precedence; errors never switch providers. See [Discover defaults and return state](DISCOVER_PROVIDER_STATE.md). This flag is public UI configuration, not backend authorization. The backend requires private pilot/shared-budget flags, migration 005 singleton, User-Agent and stable secret. Public access additionally requires the exact private public switch; otherwise tester sessions/allowlist apply. The [Library integration](OPEN_LIBRARY_LIBRARY_INTEGRATION.md) supports exact selected-Edition saving from the trusted server cache and persisted public details, without new upstream requests or an edition-catalogue route. See the [public access rollout](OPEN_LIBRARY_PUBLIC_ACCESS.md) and [MySQL requirements](OPEN_LIBRARY_MYSQL_BUDGET.md#migration-and-activation-requirements); historical file-lock diagnostics are not active setup prerequisites. Anonymous queryless deployment verification requires exactly 404/401/422 for configured `disabled`/`tester-only`/`public` modes respectively; public validation consumes IP admission without upstream I/O.

Admission uses an immediate MySQL row-lock attempt; completion has a short server lock timeout. Lock/ordinary interval contention and reservations younger than ten seconds return `503 provider_busy` with `Retry-After: 2`. Reservation age is inferred from its original sixty-second deadline; repeated admissions do not refresh it. Reservations at least ten seconds old or with an uncertain future start, and longer provider-failure cooldowns, return `provider_unavailable` with `Retry-After: 60`. Recent is a retry hint, not proof that the owner is alive. Every outstanding reservation blocks new provider calls regardless of age; stranded reservations require deliberate offline recovery and never expire automatically. No external retry or queue was added. The frontend waits before manual Retry and sends nothing automatically when that wait expires. Google discovery retains provider order/all candidates with official attribution and prominent book links; language restrictions are requests with a caveat, and Newest is no longer advertised.

### IGDB Games pilot

RAWG is the default Games catalogue and the catalogue used by All and the board Discover picker. With `IGDB_ENABLED=true`, a signed-in allowlisted tester sees the Games catalogue selector and can explicitly request `GET /api/v1/discover/game?provider=igdb&q=…` and `GET /api/v1/media/game/igdb/{sourceId}`. Search returns at most 20 games in provider order, retaining distinct same-name products. Detail requires a single exact ID (canonical decimal 1–2147483647). Each read uses one expanded games query. Owners of IGDB Library entries and board placements may receive a private `savedSummary` when live detail is unavailable. These responses bypass the shared browser detail cache.

An explicit Library add uses the existing `POST /api/v1/library` identity payload. The server requires pilot eligibility even when a shared catalogue row already exists. An unseen save resolves one exact ID with the existing provider admission and leaves retries to the user. New Tier List placements require a saved IGDB entry in the same user's Library and current pilot eligibility. Existing placements remain editable after Library removal or pilot shutdown. Legacy imports and direct board preparation reject IGDB identities.

Before any activation, obtain owner approval for the pilot audience, current [IGDB usage conditions](https://api-docs.igdb.com/), [Twitch agreement](https://legal.twitch.com/legal/developer-agreement), application token obligations, attribution, retention, artwork and public display. Keep both switches off until the corresponding permissions are clear. Use one [confidential Twitch app](https://dev.twitch.tv/docs/authentication/register-app/) per environment with a single coordinated consumer. Keep credentials, bearer tokens and state out of frontend variables, logs, backups of public assets and source control.

Set a stable `APP_ENV` and an absolute path to a persistent PHP-writable directory outside every release, checkout and web root, separate from sessions. Require mode 0700 on Linux. Verify all participating workers share reliable nonblocking `flock`, atomic same-directory rename and a consistent clock across releases. Unsupported hosting or another uncoordinated consumer blocks activation. Only the private mode-0600 state file holds token data, expiry, a credential generation marker, recent completions and cooldown. Rotating the secret invalidates the cached token while preserving limits. The client renews on demand within 60 seconds of expiry.

The stable lock admits one in-flight request across workers (below eight) and rejects contention immediately. Four completions in the preceding second block another start. Requests also use the existing route, network, account and shared provider limits. Twitch has a separate three-renewal minute budget. A single re-admitted read after a 401 shares the original eight-second transport deadline. Search converts straight quotes and backslashes to spaces. A search with no terms after normalization returns an empty result without a provider request. An upstream 400 without Retry-After counts against admission and fails only that request. Shared pauses preserve upstream Retry-After, while client hints are capped at one day.

Before activation, verify that PHP-FPM's `request_terminate_timeout` and any hosting-imposed worker execution limits comfortably exceed the eight-second transport deadline. Allow time for application admission, filesystem operations and the final state write. A worker killed after reservation or a failed final write can leave a pending marker.

Check the private PHP log for `IGDB coordination: pending_reservation` when a worker acquires the lock and finds that marker, `IGDB coordination: invalid_state` for unreadable or invalid state, and `IGDB coordination: state_write_failed` when state cannot be persisted. A failed final write preserves the pending marker. Workers refuse new transfers while the pending or invalid state remains. Disable the pilot, drain workers, investigate private storage and establish that all provider pauses have elapsed before authorized offline state recovery. Never clear a live lock or reset counters to bypass limits.

Switching IGDB off stops live reads, new Library adds and new board placements, even for known catalogue IDs, and suppresses IGDB images. Retain the compatible readers and permitted owned summaries for ratings, removals, list membership and existing board edits. Public cards default to a neutral game label and omit artwork. Both PNG renderers replace IGDB items before text or image processing. Boards containing IGDB skip automatic uploads because the server cannot verify rendered pixels. Custom covers remain independent. This candidate uses the existing schema. After IGDB writes, keep rollback at or above the PR #51 reader version and follow the approved retention policy.

### Public media detail API

`GET /api/v1/media/{mediaType}/{source}/{sourceId}` returns `{ "data": <normalized detail> }` for `book/google-books`, `movie/tmdb`, `tv/tmdb`, `game/rawg`, and persisted `book/open-library` Editions. Open Library details read previously trusted shared metadata only, clearly identify their saved-search provenance and return 404 when the Edition has not been persisted. This endpoint needs no authentication or CSRF and exposes only public provider metadata. Successful responses use `Cache-Control: no-store`. Opening details may write durable limiter counters. Media, Library and List rows stay unchanged. The public Vue detail page uses `/media/:mediaType/:source/:sourceId`. Discover, Library and Custom List cards link there. Authenticated Library controls and lazy Add to List use separate private APIs. [Frontend cache and navigation behavior](../PROJECT_CONTEXT.md#search-navigation-and-caching)

Google Books IDs allow 1–191 ASCII letters, digits, underscores, or hyphens. TMDb/RAWG IDs remain positive decimal strings of at most 20 digits, without leading zeroes. Fixed route prefixes and route-specific parameter validators reject unsupported identities, encoded separators, and traversal before provider access. Existing Library/List route IDs keep their numeric constraints. `MediaRules::isValidSourceId()` is shared with Library body validation, whose trimming and 422 error behavior remain unchanged.

Open Library supports canonical `OL…M` Edition IDs of at most 32 characters, with a positive decimal number without leading zeroes. `OL…W` Work IDs are separate metadata, never save/detail identities. Work metadata, raw publication strings and language tags are labelled separately in persisted details; unknown fields are omitted rather than inferred.

The independent `media_detail_ip` policy allows **30 requests per 60-second fixed window per observed IP**, shared across all four detail types. It uses `REMOTE_ADDR`, ignores untrusted forwarded headers, and returns 429 `rate_limited` with `Retry-After` once exhausted. Existing limiter storage and `RATE_LIMIT_SECRET` are required outside testing; failures return safe 503 `service_unavailable`. Discover keeps its separate 60-per-minute policy. Verify real client-IP handling on staging.

Invalid client identities return 404 `not_found`; provider-confirmed missing items return 404 `media_not_found`. Provider timeouts, authentication/authorization failures (401/403), quota responses (429), upstream 5xx, or missing required provider credentials return 503 `provider_unavailable`. Malformed/mismatched payloads return 502 `provider_error`. Error bodies/logs never include raw upstream responses, provider request URLs, or credentials. Google Books continues to use optional backend `GOOGLE_BOOKS_API_KEY`, never the frontend browser key; TMDb/RAWG require their existing backend credentials.

### Database and HTTP tests

**Destructive tests:** `composer test` drops and recreates tables in the separate local `myfunlist_test` database.
Create a disposable database with that exact name first. Never use data you need to preserve or production configuration.
Tests that modify database data require explicit `APP_ENV=testing`, exact `DB_DATABASE=myfunlist_test`, and
`DB_HOST=127.0.0.1` or `localhost` before connecting. The development database is not reset by tests.

In PowerShell, run from `backend/` in a separate test terminal:

```powershell
$env:APP_ENV = 'testing'
$env:DB_DATABASE = 'myfunlist_test'
$env:DB_HOST = '127.0.0.1'
composer test
```

Close that terminal before starting development servers so the test environment is not reused accidentally.
The suite checks database safety, discovery, API foundation, schema, rate limits, authentication/Profile,
Library, legacy import, and Custom Lists. HTTP tests use fake provider details.

The PR workflow uses a fresh MariaDB 11.8.9 service with a dedicated fixture user and a runner-mapped loopback port. The application connection sets `utf8mb4_unicode_ci`, native PDO prepares and UTC explicitly. Run `php backend/tests/database_standard.php` with the guarded variables before parity testing locally. The schema suite covers fresh schema creation, incremental migrations and release readiness. The PR workflow uses only synthetic credentials.

Check installed and running versions separately. `mariadb --version` or `mysql --version` reports the client. A read-only `SELECT VERSION()` on the intended local connection reports the server that actually answered. The review workstation had an installed XAMPP client and server binary at MariaDB 10.4.32. The loopback server did not respond at the time of inspection.

For staging parity, leave any persistent local installation and its data alone. Start a disposable container on a different loopback port, wait until healthy, and run tests in a dedicated shell. Use only a newly created container without persistent volumes.

```powershell
docker run -d --rm --name myfunlist-parity -p 127.0.0.1:33389:3306 -e MARIADB_RANDOM_ROOT_PASSWORD=1 -e MARIADB_DATABASE=myfunlist_test -e MARIADB_USER=myfunlist_test -e MARIADB_PASSWORD=disposable-fixture mariadb:11.8.9
docker exec myfunlist-parity healthcheck.sh --connect --innodb_initialized
if ($LASTEXITCODE -ne 0) { throw 'Wait for the disposable database to become healthy.' }
$env:APP_ENV = 'testing'
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '33389'
$env:DB_DATABASE = 'myfunlist_test'
$env:DB_USERNAME = 'myfunlist_test'
$env:DB_PASSWORD = 'disposable-fixture'
php backend/tests/database_standard.php
if ($LASTEXITCODE -ne 0) { throw 'The target does not meet the database testing standard.' }
composer --working-dir=backend test
docker stop myfunlist-parity
```

Use the database job on the review PR when local parity is unnecessary. Documentation and other low-risk PRs avoid that job. Plan any persistent server upgrade separately with a private backup, verified isolated restore and explicit cutover approval.

### Account recovery and email verification

Migration 014 adds nullable verification timestamps, token digests and a temporary account mail queue. Existing accounts keep their passwords and session versions. Registration retains its existing contract. A signed-in user can supply their current password in Profile and confirm the emailed link from the same signed-in account. Their address then becomes eligible for password reset.

- `POST /api/v1/auth/recovery/request` accepts `email` and returns the same generic `202` for all well-formed email requests admitted by the requester IP policy. The HTTP path applies shared queue admission and enqueues the normalized address without querying users, mail delivery budgets or provider state. Unknown and unverified addresses receive the same response, including when recipient or global delivery limits suppress an email.
- `POST /api/v1/auth/recovery/reset` accepts `token`, `newPassword` and `confirmPassword`. It reuses the password hasher and updates the password, records the reset timestamp, deletes outstanding reset tokens, bumps the session version and queues one password-reset notice in the same transaction. The worker discards reset requests queued at or before that timestamp. The browser returns to Login if the user remains on the reset form. The affected sessions become invalid on their next protected request.
- `GET /api/v1/account/email-verification` returns the signed-in account's verification status. `POST` to its `/request` accepts `currentPassword`. `POST` to its `/confirm` accepts `token` and requires the same account. All recovery mutations use CSRF and all recovery API responses use `private, no-store`.

The CLI mail worker takes a transport and a configured HTTPS origin. It checks queue age, account eligibility and durable MySQL delivery limits before sending. Defaults are ten reset requests per observed IP per hour, one reset delivery per recipient per 15-minute window and three per recipient per UTC day. The 60-attempt UTC-day total reserves 20 attempts for reset links, 20 for password-reset notices, 10 for verification links and 10 for signup links. Verification queue admission is limited to 20 requests per 10-minute fixed window across accounts after the current password check. Exhaustion returns 429 with Retry-After. Reset requests have a separate queue budget. The worker coalesces requests while a current link is valid. Reset links expire after 15 minutes and verification links after 30. Links keep the secret in the fragment, and opening them leaves proof unused until a successful POST. The database holds digests. Recovery link requests expire from dispatch after ten minutes. Password-reset notices take priority when due. A notice blocked by the notice or total quota stays queued until the next eligible window, up to 48 hours after it was queued. Expired jobs are pruned on queue activity. Mail payloads and transport exception details belong outside logs. After an ambiguous delivery error the worker drops the attempt and keeps the link usable until expiry in case the recipient received it.

`ACCOUNT_RECOVERY_ENABLED`, `VITE_ACCOUNT_RECOVERY_ENABLED`, `ACCOUNT_MAIL_ENABLED` and `ACCOUNT_MAIL_SCHEDULE_ENABLED` default to false. The Resend CLI reads only backend configuration. The application routes keep their own activation switches. [Worker configuration and scheduling](DEPLOYMENT.md#account-recovery-mail)

Run `php backend/tests/account_mail.php` to check CLI configuration, outgoing requests and failure reporting with synthetic Resend responses. This test needs neither network access nor a database. After running the schema suite against the disposable loopback database, run `php backend/tests/account_recovery_http.php` with the same guarded environment. It starts loopback PHP servers and drains mail into memory. For desktop and mobile UI coverage, set `MYFUNLIST_UI_TEST_ACCOUNT_RECOVERY=true` and run `npm run test:ui -- tests/ui/accountRecovery.spec.js`. [Headless UI isolation](HEADLESS_UI_QA.md#isolation-and-failure-handling)

### Email-first registration

Migration 015 adds `pending_signups`. The two signup endpoints require exact `EMAIL_SIGNUP_ENABLED=true` and `ACCOUNT_MAIL_ENABLED=true`. The frontend additionally uses `VITE_EMAIL_SIGNUP_ENABLED=true`. With registration off, the registration page provides a login link and the API returns 404. The former direct registration endpoint is retired.

- `POST /api/v1/auth/register/request` takes `{ "email": "reader@example.test" }` and returns the same 202 for valid new and existing addresses admitted by the requester limits. Request admission allows three requests per observed IP per UTC day and retains the hourly cap of 10. Either IP limit returns 429 with `Retry-After`. Across IPs, queue admission allows 20 attempts per minute. The worker checks account eligibility asynchronously. Repeated requests coalesce while a row is queued or a token is live.
- The worker runs due recovery jobs first and uses up to five of its 20 batch slots for signup. Signup has 10 attempts per UTC day and three per recipient, inside the 60-attempt shared total. Queued rows expire after 15 minutes. Issuance replaces the queued state with a SHA-256 digest and a 30-minute expiry before calling the transport. If delivery is uncertain, the link can still work if received. A fresh request can send another link after expiry. After migration 015, active worker runs prune expired signup rows in bounded batches, including during a signup pause when recovery delivery continues.
- The HTTPS fragment link opens `/complete-signup` and leaves proof unused until the user submits a password. `POST /api/v1/auth/register/complete` takes `{ token, password }`, allows 20 attempts per observed IP per 15 minutes and requires CSRF like the request endpoint. One transaction consumes valid proof and inserts the verified account. Expired, replayed and duplicate proofs receive the same invalid-link response. Successful signup returns 201 and directs the user to the existing sign-in flow. The requesting browser's session stays intact.

Run `php backend/tests/signup_http.php` after the guarded schema test for isolated HTTP and captured-mail coverage. Run `npm run test:ui -- tests/ui/signup.spec.js` for the default-off case, and repeat with `MYFUNLIST_UI_TEST_EMAIL_SIGNUP=true` for the synthetic enabled flow. [Activation prerequisites](DEPLOYMENT.md#email-first-registration)

For a separately authorized provider test before the custom domain is available, use an isolated checkout with only synthetic accounts. Set `APP_ENV=testing`, `DB_HOST=127.0.0.1` and `DB_DATABASE=myfunlist_test` against a disposable database with migration 014. Set `ACCOUNT_MAIL_FROM=onboarding@resend.dev`, `ACCOUNT_MAIL_RESEND_TEST_RECIPIENT` to the Resend account's own controlled inbox, and supply a private sending key. Use that same address on the synthetic MyFunList account. For browser link checks, place a local TLS proxy in front of the isolated app and set `ACCOUNT_MAIL_ORIGIN` to its browser-reachable HTTPS origin. Keep scheduling off. Enable recovery and delivery only in this isolated configuration, validate with `php backend/bin/account-mail.php --check-config`, then queue a verification request and run `php backend/bin/account-mail.php` manually. The worker refuses to send any other recipient's mail in this mode. Confirm the verification in the isolated app before exercising reset and its notice. Use the frontend flag if checking links through the UI. [Resend test sender restriction](https://resend.com/docs/knowledge-base/403-error-resend-dev-domain)

## Resource protection

[Resource limits](../backend/config/resource_limits.php) defines the application defaults. Catalogue-backed saves and existing entries need no provider HTTP. TMDb, RAWG and server-side Google Books share one allowance for each provider across Discover, Detail, Library and Tier List Prepare. Admission runs just before the outbound transfer and commits all counters together. Each provider keeps the 6-start burst and 30/minute global ceilings. Across Discover, Detail, Add and Prepare, each signed-in account and each network can use up to 3 starts per burst window and 12/minute per provider. Anonymous traffic can use at most 2 per burst window and 8/minute per network within that same network allowance. Two signed-in accounts on one network share its 3/12 ceiling. Signing in or out never resets network usage. Guests as a group still share 3 per burst window and 16/minute. Imports use their own lane with 2 per burst window and 10/minute, and 1 per burst window per network and account. A single network can therefore use at most 4 starts per global burst window and 18 per minute across interactive traffic and import. The same account has those ceilings across networks for attributable traffic. The guest and import group ceilings leave room for signed-in interactive work even when both groups reach their limits. Two staggered 10-second windows limit boundary bursts. A shared IP or IPv6 /64 also shares its allowance. Authenticated reads use the validated session when present and release its lock before outbound work.

A personal limit returns `429 rate_limited`. Shared saturation returns `429 provider_capacity`. Both report retry timing. Admission can retry one confirmed pre-commit deadlock or lock timeout. Uncertain commits fail closed. A locally confirmed, unstarted transfer can return its own admission. These are admission ceilings, while concurrent worker capacity depends on host latency and process limits. Browser Google Books requests stay outside the server limiter and may share the same Google project quota.

Library Add limits new-entry attempts to 60/minute per account. The same account can hold 5,000 Library entries, 100 Custom Lists, 20,000 Custom List memberships, 50 Tier List boards and 50 active covers of up to 1 MiB each. Up to 20 covers and 20 MiB within that allowance may be custom. Custom List and board creation share a 20/hour account limit. Checks serialize growth under the owner row. Existing over-limit cover storage remains readable and removable. Replacement uses the same slot and checks the projected custom count and bytes. Cover capacity does not block board saves or local PNG export. The limits use the existing schema.

For selected authenticated slow writes, the session lock is released after identity, session version, expected account and CSRF checks. An already authorized request can finish under its original account. First-time Open Library Edition resolution through Library or Tier Lists requires the applicable pilot access. Saved Library metadata and persisted Detail remain readable without new provider work. Open Library keeps its singleton reservation, pacing and manual recovery procedure. [Open Library budget](OPEN_LIBRARY_MYSQL_BUDGET.md) · [Release verification](DEPLOYMENT.md#resource-protection-release-verification)

## API conventions

The JSON API is versioned under `/api/v1`. Successful responses use a `data` envelope, except 204 responses;
errors use an `error` envelope. Send `Content-Type: application/json` for JSON bodies and retain session cookies.
Authenticated routes derive ownership from the current session. IDs are opaque strings.
All mutations listed below require the current `X-CSRF-Token`, including registration and login.

### Tier List covers

- `PUT /api/v1/tier-lists/{id}/cover` accepts a raw `image/png` body and `X-Tier-List-Revision` with the saved revision. It returns a `coverId`. Authentication, CSRF, ownership and the cover rate limit apply.
- `PUT /api/v1/tier-lists/{id}/custom-cover` accepts a raw `image/png` body and `X-Tier-List-Revision` with the saved revision. It uses five attempts per fixed minute and 50 per UTC calendar day. Disabling uploads returns 405 for PUT.
- `DELETE /api/v1/tier-lists/{id}/custom-cover` takes the saved revision and an empty body. It removes the custom image and resets to automatic mode. It is available whenever backend Tier Lists are enabled and has a separate durable allowance of ten attempts per account per fixed minute.
- Both custom operations return `{revision, coverMode, coverId}` and require authentication, CSRF and ownership. Clients use `X-Account-ID` to bind requests to their active account. A stale revision returns `409 revision_conflict`. Account quota errors use `cover_limit` or `custom_cover_limit`. A global quota denial returns `409 global_cover_capacity`. Growth fails closed with `503 cover_storage_unavailable` when the storage quota cannot be checked. A full rate window returns `429 rate_limited` with `Retry-After`.
- `GET /api/v1/tier-lists/{id}/cover/{coverId}` serves the current PNG to the owner.
- `GET /api/v1/shared/tier-lists/cover/{coverId}` serves only a current automatic PNG with the existing `X-List-Share-Token` header for the matching board.

Both PNG reads use `Cache-Control: private, no-store` and share a 180-request per-IP minute window. Excess requests return 429 with `Retry-After` before reading the image. The backend Tier Lists gate controls these routes. The private `TIER_LIST_CUSTOM_COVERS_ENABLED=true` setting gates custom uploads and exposes the upload capability in owner board responses. An owner with an existing custom cover can still reset. The frontend Tier Lists gate controls the owner and discovery cover UI. [Storage and lifecycle](TIER_LISTS_DESIGN.md#custom-covers)

Database-backed rate limits protect login, registration, TMDB/RAWG discovery, public Media Detail requests, Library import, and password changes.
Blocked requests return 429 with `Retry-After`; limiter configuration or storage failures return a generic 503.
Google Books browser search is outside the PHP limiter. Production client-IP and session requirements are in [Deployment](DEPLOYMENT.md).

### Health and discovery

- `GET /api/v1/health` checks database connectivity and returns `{"data":{"status":"ok"}}` when available.
- `GET /api/v1/discover/{movie|tv|game}?q=...` provides public, read-only search through TMDB or RAWG.
  Results are normalized without storing search results. Google Books search is browser-side.

### Authentication flow

1. Call `GET /api/v1/auth/csrf` with cookies enabled.
2. Send its `data.csrfToken` in `X-CSRF-Token` for `POST /api/v1/auth/login`, with JSON `email` and `password`. Use the separate request and completion endpoints for [email-first registration](#email-first-registration).
3. Login rotates the session ID and CSRF token. Fetch a new token before another mutation.
4. `GET /api/v1/auth/me` returns the authenticated user with `id`, `email`, nullable `displayName`, and UTC `createdAt`.
5. `POST /api/v1/auth/logout` requires authentication and CSRF, destroys the session, and expires the cookie.

Local HTTP uses a host-only HttpOnly, SameSite=Lax cookie; production HTTPS adds Secure.
Authentication is not stored in browser localStorage. Production session storage requirements are documented in [Deployment](DEPLOYMENT.md#configuration).

Login and Register accept an optional client-side `returnTo` parameter for validated media details, Discover searches and specified Library or Lists landing and creation routes. The validator checks the raw path, supported IDs, route-specific search parameters and feature availability. Switching between these pages preserves a valid target, and successful login replaces the page with the destination or the default Library. An already authenticated session offers Continue for a valid target. Signup mail carries only account creation proof. Account data, private detail origins and mutations stay outside this mechanism.

Discover Add carries the selected public result and the submitted search context. In-session returns reuse existing display snapshots, including the unsubmitted draft when retained. Refresh rebuilds the public search from its URL. For Open Library, the exact Work and Edition identify the return card. Each save still requires an explicit action and the existing trusted Edition resolution. [Discover snapshots](DISCOVER_PROVIDER_STATE.md#display-snapshots-and-api-caches)

### Profile and password

- Authenticated `GET /api/v1/profile` returns `{user, publicProfile}`. The existing `user` shape is unchanged.
- To save public profile settings with `PATCH /api/v1/profile`, send `displayName`, `username`, `biography`, `avatarUrl`, and `visibility` together. This returns `{user, publicProfile}`. A display-name-only update still returns `{user}`.
- `PATCH /api/v1/profile` accepts `{"displayName":"Example User"}` or `{"displayName":null}` to clear it.
  The name is optional, non-unique, and at most 80 Unicode characters after trimming. Email is read-only.
- `POST /api/v1/account/password` accepts `{"currentPassword":"...","newPassword":"..."}` and returns 204 on success.
  It keeps the current session authenticated while rotating its ID and CSRF token; fetch a new token before another mutation.
  Other sessions are revoked through the account session version.

Registration and password changes require 12–128 characters. With PHP's `PASSWORD_DEFAULT` fallback,
passwords are also limited to 72 bytes. Argon2id is used when available.

The protected API checks the durable session version on every authenticated request. Password change updates the hash and increments the version atomically before rotating the current session ID and CSRF token. Older sessions receive 401 on their next protected request. Login uses the version of the credential snapshot it verified and a conditional rehash to protect against concurrent password changes. Requests authorized before a password change may finish under their original identity. Migration 012 initializes existing accounts at version 1. Pre-upgrade sessions must sign in again. Follow the [deployment procedure](DEPLOYMENT.md#database-backup-and-rollback) for the authentication cutover.

#### Public profiles

Migration 009 leaves existing and new accounts Private, with no assigned username. Private accounts can reserve a username. Usernames use 3 to 30 ASCII letters, numbers or underscores and are stored in lowercase. Reserved names are rejected. A Public profile requires a username. The unique index decides competing claims and the losing save returns 409 `username_in_use` without changing any fields. Changing the username removes the previous URL immediately and releases that username for other accounts.

| Route | Access and response |
| --- | --- |
| `GET /api/v1/profile/username-availability?username=example` | Session owner. Returns `{username, available}` for a valid name. The current owner's saved username is available to them. |
| `GET /api/v1/profile/preview` | Session owner. Returns the public projection of their own saved profile and Public lists even when their profile is Private. The UI overlays the unsaved form locally. |
| `GET /api/v1/public-profiles/{username}` | Anonymous. Finds a Public profile by username. Private and missing profiles both return 404 `profile_not_found`. The frontend route is `/u/:username`. |

The preview and public reads accept `kind=lists` (default) or `kind=tier-lists` and an optional `after` cursor. Both return `{profile, counts, tierListsEnabled, items, nextCursor}`. The profile contains only username, display name, biography and avatar URL. Counts cover Public lists. Each page contains at most 12 cards with a title, description excerpt, item count, current sharing token, up to three artwork samples and up to four tier colors. Pass `nextCursor` back as `after` to continue, and treat it as opaque. The backend gate hides Tier List counts and cards, and the UI shows Tier Lists when both gates are enabled.

Every profile read is uncached. Public reads are limited to 60 per minute per server-observed IP. Availability checks are limited to 30 per minute per signed-in account. A profile visibility or username change leaves list sharing untouched. A list that is deleted, made Private or made Unlisted disappears from new profile responses. Link replacement is reflected in new card links.

Biography is optional multiline plain text, limited to 500 Unicode code points. The optional avatar URL must use HTTPS and a qualified hostname without credentials, IP literals or local hostnames. The browser requests it directly with no referrer and uses initials for a missing, rejected or broken image.

#### Community discovery

`GET /api/v1/community` is anonymous and uses `Cache-Control: private, no-store` on all responses. The shared limiter allows 60 requests per minute per server-observed IP and returns 429 with `Retry-After` on exhaustion. The service uses stored media metadata and makes no provider API requests.

| Parameter | Values |
| --- | --- |
| `kind` | `lists` (default), `tier-lists`, `people`. A disabled Tier Lists API returns 404 for that kind. |
| `q` | Optional case-insensitive substring (up to 120 Unicode code points). Characters such as `%` and `_` are literal. |
| `media` | Empty for all media, or `book`, `movie`, `tv`, `game` for lists containing that type. Tier Lists use saved provider or custom items, including Unranked. People accepts only the empty filter. |
| `sort` | `newest`, `updated`, `name`, or `relevance` with a query. Defaults to `newest` when browsing and `relevance` when searching. |
| `page` | 1–10,000, default 1. Each response contains up to 12 items. |

List search matches title, description, owner username and owner display name. People search matches username and display name. Relevance prioritizes exact matches. All orders use the record ID as the final tie-breaker. Page numbers apply to the currently eligible snapshot, so changes between requests can shift results across page boundaries. The frontend stores the tab, submitted query, active filters, sort and page in `/community` URLs. Changing a search, tab, filter or sort returns to page 1.

The response contains `{items, nextPage, tierListsEnabled}`. A list card reuses the public-profile list projection and adds `owner: {username, displayName}`. Only Public lists with a current valid share token and a Public owner with a valid username qualify. People cards contain username, display name, biography excerpt, avatar URL and counts of the same eligible lists. When Tier Lists are disabled, the Tier List count is omitted. People can appear with zero Public lists. Ineligible lists and profiles do not contribute to page availability, results or counts. Share links remain valid under their existing list-level settings when a profile becomes Private.

Migration 010 assigns one UTC migration-time baseline to existing Public profiles and Public lists because their historical publication dates are unavailable. A profile starts a new publication period each time it becomes Public. A list starts a new publication period each time it becomes Public from Private or Unlisted. Leaving Public clears that record’s publication date. A list’s discovery date is the later of its own publication and its owner’s profile publication. Link replacement and username changes preserve the current publication period. Recently updated uses the later of discovery and saved list changes for lists, and the most recent saved public profile field change or publication for People.

### Account and Library reliability

- The shared API client captures the tab’s account before any CSRF fetch and sends one `X-Account-Id` on private requests. Delayed operations keep their captured identity and context checks. Public and shared requests omit the header. The private IGDB reads pass their account explicitly so pilot access errors stay local to the feature.
- After `403 invalid_csrf`, the client forgets the rejected token if it is still cached. The next user-initiated attempt fetches a fresh token. Writes are never replayed automatically, and a Tier List Save keeps the draft and revision for manual retry.
- Sign-in, registration and session restoration finish once the identity is known. A shared account-scoped Library request runs separately, with an 11-second deadline and retry. The Library distinguishes loading, empty, loaded and failed outcomes. Tracking availability remains unknown after a failed read until a read succeeds. A protected request returning 401 still expires the session.
- Legacy import captures the account and authentication generation. It checks them before each continuation and write, and stops on logout, expiry or account change. The Library read and import API compare the expected account with the authenticated session. Already-dispatched work can finish for its original account. Saved batches and the browser copy support an explicit duplicate-safe retry. Interruption feedback is scoped to the matching account and browser-copy fingerprint during the current app instance.
- Remove/Undo defers deletion for eight seconds and preserves the original entry and memberships on Undo. Open Custom Lists reconcile after committed deletion. Stale reads cannot repopulate invalidated details, and failed reconciliation offers a retry. [Remove/Undo behavior](LIBRARY_REMOVE_UNDO.md)

### Library

All Library routes require authentication:

| Method and path | Purpose |
| --- | --- |
| `GET /api/v1/library` | Read the account Library |
| `POST /api/v1/library` | Add a media identity |
| `PATCH /api/v1/library/{entryId}` | Change `status`, `rating`, or both |
| `DELETE /api/v1/library/{entryId}` | Remove a Library entry and its list memberships |
| `POST /api/v1/library/import` | Import legacy personal tracking data |

Add with `{"media":{"source":"tmdb","mediaType":"movie","sourceId":"123"}}`.
The server resolves authoritative provider metadata on first add; later adds reuse shared cached media.
For `open-library/book`, first add resolves only an unexpired trusted search snapshot under shared IP admission and issues no provider request. A 409 `edition_unavailable` requires an explicit renewed search and inspection; conflicting snapshots may continue to fail until expiry. Existing persisted media and duplicate adds remain reusable without another lookup. See the [integration design and verification gap](OPEN_LIBRARY_LIBRARY_INTEGRATION.md).
New entries return 201 with `added: true`; duplicates return 200 with `added: false`.
Use `userMedia.id` from responses as `entryId` for updates and deletion.

Matched Library DELETE requests write a private PHP diagnostic with a server-generated request ID, UTC time,
release when available, route template, application status, allowlisted error code, and the last observed phase
and transaction outcome. A confirmed commit records PDO success. The application status records the response
PHP prepared. An absent event is inconclusive unless gateway evidence establishes that it never forwarded the
request. After an ambiguous response, use fresh authenticated Library and Custom List reads to check persisted state.

Statuses are media-specific; personal ratings are nullable values from 0.5 to 10 in 0.5-point increments.
Provider ratings are separate from personal ratings.

Import accepts identity and personal state, for example:

```json
{
  "items": [{
    "media": { "source": "tmdb", "mediaType": "movie", "sourceId": "123" },
    "userMedia": { "status": "watched", "rating": 8.5, "addedAt": "2026-09-20T12:00:00Z" }
  }]
}
```

The API accepts the legacy envelope of up to 200 items and 128 KiB. The frontend targets 50 items and stays below 120 KiB. One bounded lookup recognizes already-owned items without consuming the 50 growth attempts allowed per batch. A batch starts at most four upstream transfers and stops starting work at its eight-second application deadline. The server clamps each transfer to the remaining time. Import allows 12 batches/minute and 400/hour per account to bound request bursts while leaving room for the small continuation batches within the separate outbound lane. Database and host timings can extend the overall HTTP response beyond the application deadline.

Deferred entries retain `status: "failed"` and count in `summary.failed` for older clients. An additive `continuation` lists those request indices, an optional pause reason and retry delay. Current clients show progress and the next scheduled attempt. They continue after confirmed progress and retry timed throttles without user interaction. Each run is limited to 360 requests, two hours and six waits without progress. It stops on account changes or explicit pause, and requires manual action for storage quotas or failures without a usable retry time. A cold collection remains limited by provider capacity, with up to six same-provider starts per minute for one account or network under ideal conditions. Completed writes and the original browser copy are retained. Pausing in flight can discard a response after the server commits. Resuming recognizes those rows as already present, so the session summary can show them under existing instead of imported. Reloading can restart from that copy and safely encounter existing entries.
Existing account state wins conflicts. The frontend offers an explicit import, preserves the browser copy
for recovery, and leaves partial failures retryable.

### Custom Lists

All list routes require authentication; all mutations require CSRF.

| Method and path | Purpose |
| --- | --- |
| `GET /api/v1/lists` | Read current-user list summaries |
| `GET /api/v1/lists/memberships` | Read up to 500 account-owned `{listId, userMediaId}` pairs, without media metadata |
| `POST /api/v1/lists` | Create a list with required `title` and optional `description` |
| `GET /api/v1/lists/{listId}` | Read owned list metadata and Library-shaped `items` |
| `PATCH /api/v1/lists/{listId}` | Edit title or description |
| `DELETE /api/v1/lists/{listId}` | Delete the list |
| `POST /api/v1/lists/{listId}/items` | Add a current Library entry with `{"userMediaId":"84"}` |
| `DELETE /api/v1/lists/{listId}/items/{entryId}` | Remove list membership only |

Adding membership returns 201 with `added: true`, or 200 with `added: false` when already present.
Removing a Library entry automatically removes its list memberships.
Owner routes remain private across every visibility setting. Anonymous viewing uses the separate [list sharing routes](#list-sharing).

Membership reads use the authenticated session, return `Cache-Control: no-store`, and do not require CSRF or write data.
The response is `{"data":{"memberships":[{"listId":"2","userMediaId":"84"}],"nextCursor":null}}`.
Pairs are ordered numerically by list ID, then Library entry ID; IDs remain opaque strings.
When more rows exist, `nextCursor` contains the final returned `{listId,userMediaId}` pair.
Pass its values as `?afterListId=2&afterEntryId=84` to continue. Both cursor fields are required together;
malformed fields and additional query parameters return 422. Account ownership cannot be supplied by the client.
Each page uses one bounded ID-only query; both list and Library ownership are checked.

Library/Media Detail pickers share one lazy, account-scoped pagination load and wait for every page before enabling Add.
Partial or failed loads never confirm absence; Retry starts a new read. Local mutations update membership knowledge,
and mutations during a load restart the snapshot (at most three attempts before an explicit retry is required).
Account transitions and Library removal clear this cache and reject late results. Other tabs/devices require a refresh.
The non-destructive `test:api` suite includes `tests/list_memberships_api.php`, using the real route/session pipeline
and storage doubles that reject all SQL except the bounded ownership-scoped membership read.

### List sharing

Migration 008 adds visibility and a share token to each list type. Existing and new lists default to Private. Unlisted and Public both support anonymous viewing by link. Public lists can also appear on a Public profile. [Public profiles](#public-profiles)

| Method and path | Access and purpose |
| --- | --- |
| `GET /api/v1/list-sharing/{kind}/{id}` | Read the owner's `{visibility, shareToken}` settings. |
| `PUT /api/v1/list-sharing/{kind}/{id}` | Save `{visibility, replaceLink?}` as the owner with CSRF. |
| `GET /api/v1/shared/{kind}` | Read a shared list using the `X-List-Share-Token` request header, without a session. |

`kind` is `lists` or `tier-lists`. Tier List routes respect the existing feature gate. Each new link uses 256 bits from `random_bytes`. The web path `/shared/{kind}#<token>` keeps the token in the URL fragment. The frontend sends the token only to the same-origin API, without cookies or redirects. Shared reads use `Cache-Control: no-store`, `X-Robots-Tag: noindex` and a 60-per-minute limit per observed IP. Missing, revoked and malformed links return the same 404. Shared responses include only saved list metadata and ordered cards or tiers, with no account identifiers, tracking, owner IDs or tokens. Artwork loads without a referrer.

Changing visibility or choosing **Replace link** revokes the old link. Private clears the token entirely. Deleting a list removes its link. Changing sharing settings leaves ordering, content timestamps and the Tier List board revision intact. Guests see saved content, including custom media and Unranked. Copies people already made of shared content remain available to them.

## Headless browser QA and review workflow

Playwright runs separately from Node unit tests and the build. Use [Headless UI QA](HEADLESS_UI_QA.md) for the local harness and evidence procedure, and [Independent PR review](../AGENTS.md#independent-pr-review) for the reviewer handoff.

## Third-party attribution

Provider links, attribution information, and licensing status are in the [README](../README.md#third-party-services).
Keep the TMDB logo and notice and the RAWG backlinks wherever their data is displayed.
Metadata and artwork remain subject to their owners' rights; review provider terms before commercial use.
