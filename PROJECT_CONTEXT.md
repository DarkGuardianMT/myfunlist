# MyFunList project context

MyFunList tracks books, movies, TV and games in a private account Library. Custom Lists organize Library entries. Tier Lists rank Library, Discover and board-scoped manual entries.

## Current staging release

Hostinger staging runs [PR #31](https://github.com/DarkGuardianMT/myfunlist/pull/31) at `ec29f829d596dc88c9bf7c891edb2a31d4d9e6f6`, with migration 012 and both Tier Lists gates enabled. The first automated attempt stopped at maintenance verification and restored access to PR #30. The retry completed entirely in Actions. Independent HTTPS and host checks verified the release and its assets. The verified private backup and previous application snapshot are retained. Public launch at `myfunlist.app` remains a separate decision. [Release evidence and limits](docs/PROJECT_HISTORY.md#staging-deployment-invocation-hotfix--3-december-2026)

## Development sequence

| State | Work |
| --- | --- |
| Completed | Account & Library Reliability ([PR #29](https://github.com/DarkGuardianMT/myfunlist/pull/29)), CI & Deployment Reliability ([PR #30](https://github.com/DarkGuardianMT/myfunlist/pull/30)), Deployment Hotfix ([PR #31](https://github.com/DarkGuardianMT/myfunlist/pull/31)) |
| Current | Context Engineering & Documentation Improvement ([PR #32](https://github.com/DarkGuardianMT/myfunlist/pull/32)) |
| Next, in order | Provider & Resource Protection → Custom Tier List Covers → Library Statistics → Performance & Code Quality |

This is the agreed sequence. Review recommendations inform each task. Budget thresholds, quota policy, cover behavior, statistics definitions and performance targets still need task-level decisions. [Independent reviews and deferred work](docs/PROJECT_HISTORY.md#independent-project-reviews--3-december-2026)

## Architecture and data boundaries

- Vue 3, Vue Router, Vite, JavaScript and plain CSS live in `src/`. The frontend calls the same-origin `/api/v1` on staging and uses Vite's PHP proxy locally. Only `backend/public/` is PHP web-facing.
- PHP 8.2+, PDO and MySQL/MariaDB serve a JSON REST API. Shared provider metadata is keyed by source, media type and source ID. Personal tracking is account-owned, and Custom List memberships refer to `userMedia.id`. API IDs are opaque strings. [API contracts](docs/DEVELOPMENT.md#api-conventions)
- Tier Lists use revision-checked aggregate saves and in-memory drafts. PNG export uses the current draft. Automatic covers use the saved revision and bounded storage. List visibility, share tokens, opt-in public profiles and Community discovery have distinct ownership and visibility checks. [Tier Lists](docs/TIER_LISTS_DESIGN.md) · [Sharing](docs/DEVELOPMENT.md#list-sharing) · [Community](docs/DEVELOPMENT.md#community-discovery)

## Account and Library reliability

PHP sessions and CSRF protect private state. Password changes revoke older sessions through the migration 012 session version. Private work stays account-scoped, including legacy import continuations. Library loading and retry are independent of sign-in. Deferred Remove/Undo keeps memberships intact until deletion commits, then reconciles open Custom Lists. [Account and Library contracts](docs/DEVELOPMENT.md#account-and-library-reliability) · [Removal and Undo](docs/LIBRARY_REMOVE_UNDO.md)

## Search, navigation and caching

TMDb and RAWG use PHP. Google Books discovery runs in the browser, with separate server-side save/detail resolution. Movies is the Discover default. Books defaults to Open Library when its frontend flag is enabled, otherwise Google Books. Explicit provider choices take precedence. Open Library uses trusted exact-Edition identities and fail-closed shared MySQL admission. Public caches are bounded and held in memory. Private return and cache state stay account-scoped. [Discover state](docs/DISCOVER_PROVIDER_STATE.md) · [Edition integration](docs/OPEN_LIBRARY_LIBRARY_INTEGRATION.md) · [MySQL budget](docs/OPEN_LIBRARY_MYSQL_BUDGET.md)

## Release readiness

Public launch still requires the [release checklist](docs/DEPLOYMENT.md#public-release-checklist). Account recovery, email changes and other public launch decisions remain open. Tier Lists physical-device and screen-reader acceptance and MySQL 8 verification remain separate work. [Documentation map](README.md#documentation)
