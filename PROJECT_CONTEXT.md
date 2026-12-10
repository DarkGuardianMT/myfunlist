# MyFunList project context

MyFunList tracks books, movies, TV and games in a private account Library. Custom Lists organize Library entries. Tier Lists rank Library, Discover and board-scoped manual entries.

## Current staging release

Hostinger staging successfully released [PR #33](https://github.com/DarkGuardianMT/myfunlist/pull/33) at `40dbada6e83cbd3559941795b8987d29645484cc` on 5 December 2026. Required PR verification and staging deployment passed. The release includes provider and account resource protection and uses the existing migration 012 schema. Public launch at `myfunlist.app` remains a separate decision. [Release evidence](docs/PROJECT_HISTORY.md#provider-and-resource-protection-staging-release--5-december-2026)

## Development sequence

| State | Work |
| --- | --- |
| Completed | Account & Library Reliability ([PR #29](https://github.com/DarkGuardianMT/myfunlist/pull/29)), CI & Deployment Reliability ([PR #30](https://github.com/DarkGuardianMT/myfunlist/pull/30)), Deployment Hotfix ([PR #31](https://github.com/DarkGuardianMT/myfunlist/pull/31)), Context Engineering & Documentation Improvement ([PR #32](https://github.com/DarkGuardianMT/myfunlist/pull/32)), Provider & Resource Protection ([PR #33](https://github.com/DarkGuardianMT/myfunlist/pull/33)) |
| Current | #34 Navigation & Lists Hub |
| Next | #35 Custom Tier List Covers |
| Then | #36 Library Statistics |
| Then | #37 Performance & Code Quality |
| Then | #38 Account Recovery & Email Verification |

Future PR numbers are provisional. Credential-specific longer-window budgets and host capacity require release evidence. [Resource protections](docs/DEVELOPMENT.md#resource-protection) · [Independent reviews and deferred work](docs/PROJECT_HISTORY.md#independent-project-reviews--3-december-2026)

## Architecture and data boundaries

- Vue 3, Vue Router, Vite, JavaScript and plain CSS live in `src/`. The frontend calls the same-origin `/api/v1` on staging and uses Vite's PHP proxy locally. Only `backend/public/` is PHP web-facing.
- PHP 8.2+, PDO and MySQL/MariaDB serve a JSON REST API. Shared provider metadata is keyed by source, media type and source ID. Personal tracking is account-owned, and Custom List memberships refer to `userMedia.id`. API IDs are opaque strings. [API contracts](docs/DEVELOPMENT.md#api-conventions)
- Tier Lists use revision-checked aggregate saves and in-memory drafts. PNG export uses the current draft. Automatic covers use the saved revision and bounded storage. List visibility, share tokens, opt-in public profiles and Community discovery have distinct ownership and visibility checks. [Tier Lists](docs/TIER_LISTS_DESIGN.md) · [Sharing](docs/DEVELOPMENT.md#list-sharing) · [Community](docs/DEVELOPMENT.md#community-discovery)

## Account and Library reliability

PHP sessions and CSRF protect private state. Password changes revoke older sessions through the migration 012 session version. Private work stays account-scoped, including legacy import continuations. Library loading and retry are independent of sign-in. Deferred Remove/Undo keeps memberships intact until deletion commits, then reconciles open Custom Lists. [Account and Library contracts](docs/DEVELOPMENT.md#account-and-library-reliability) · [Removal and Undo](docs/LIBRARY_REMOVE_UNDO.md)

## Search, navigation and caching

Desktop navigation is Discover, Library, Lists and Community, with Home on the logo. Mobile adds Home to the same destinations in its bottom bar. Lists opens My Lists at `/lists`, with Custom Lists preselected and a Tier Lists tab at `/tier-lists` when enabled. Each type retains its own creation flow, details, editor and sharing links. [Navigation and Lists hub](docs/DEVELOPMENT.md#navigation-and-lists-hub)

TMDb and RAWG use PHP. Google Books discovery runs in the browser, with separate server-side save/detail resolution. Movies is the Discover default. Books defaults to Open Library when its frontend flag is enabled, otherwise Google Books. Explicit provider choices take precedence. Open Library uses trusted exact-Edition identities and fail-closed shared MySQL admission. Public caches are bounded and held in memory. Private return and cache state stay account-scoped. [Discover state](docs/DISCOVER_PROVIDER_STATE.md) · [Edition integration](docs/OPEN_LIBRARY_LIBRARY_INTEGRATION.md) · [MySQL budget](docs/OPEN_LIBRARY_MYSQL_BUDGET.md)

## Release readiness

Public launch still requires credential quota and reset-window evidence, sanitized account quota distributions, and Hostinger client-IP, worker, connection and contention checks. Account recovery and email verification are planned for provisional #38. Tier Lists physical-device and screen-reader acceptance, MySQL 8 verification and the other public launch decisions remain open. [Resource protection verification](docs/DEPLOYMENT.md#resource-protection-release-verification) · [Public release checklist](docs/DEPLOYMENT.md#public-release-checklist)
