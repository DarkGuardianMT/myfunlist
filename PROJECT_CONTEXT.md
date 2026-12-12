# MyFunList project context

MyFunList tracks books, movies, TV and games in a private account Library. Custom Lists organize Library entries. Tier Lists rank Library, Discover and board-scoped manual entries.

## Current staging release

Hostinger staging released [PR #35](https://github.com/DarkGuardianMT/myfunlist/pull/35) at `21bfca87149312bb3a22817d2dcb96deefbef749` on 11 December 2026. The automated deployment succeeded on its first attempt. The release improves authentication return paths and refines the Lists and Discover interfaces. Public launch at `myfunlist.app` remains a separate decision. [Release evidence](docs/PROJECT_HISTORY.md#uiux-refinement-and-auth-continuity-staging-release--11-december-2026)

## Development sequence

| State | Work |
| --- | --- |
| Completed | Provider & Resource Protection ([PR #33](https://github.com/DarkGuardianMT/myfunlist/pull/33)), Navigation & Lists Hub ([PR #34](https://github.com/DarkGuardianMT/myfunlist/pull/34)), UI/UX Refinement & Auth Continuity ([PR #35](https://github.com/DarkGuardianMT/myfunlist/pull/35)) |
| Current | #36 Custom Tier List Covers |
| Then | #37 Library Statistics |
| Then | #38 Performance & Code Quality ([worker fixture and risk-based browser CI follow-up](docs/PROJECT_HISTORY.md#pr-35-independent-review-and-performance-follow-up)) |
| Then | #39 Account Recovery & Email Verification |

Future PR numbers are provisional. Credential-specific longer-window budgets and host capacity require release evidence. [Resource protections](docs/DEVELOPMENT.md#resource-protection) · [Independent reviews and deferred work](docs/PROJECT_HISTORY.md#independent-project-reviews--3-december-2026)

## Architecture and data boundaries

- Vue 3, Vue Router, Vite, JavaScript and plain CSS live in `src/`. The frontend calls the same-origin `/api/v1` on staging and uses Vite's PHP proxy locally. Only `backend/public/` is PHP web-facing.
- PHP 8.2+, PDO and MySQL/MariaDB serve a JSON REST API. Shared provider metadata is keyed by source, media type and source ID. Personal tracking is account-owned, and Custom List memberships refer to `userMedia.id`. API IDs are opaque strings. [API contracts](docs/DEVELOPMENT.md#api-conventions)
- Tier Lists use revision-checked aggregate saves and in-memory drafts. PNG export uses the current draft. Automatic covers use the saved revision and bounded storage. List visibility, share tokens, opt-in public profiles and Community discovery have distinct ownership and visibility checks. [Tier Lists](docs/TIER_LISTS_DESIGN.md) · [Sharing](docs/DEVELOPMENT.md#list-sharing) · [Community](docs/DEVELOPMENT.md#community-discovery)
- PR #36 adds owner-only PNG covers with a default-off upload switch and preserves owner removal when uploads are paused. Migration 013 supports atomic global PNG budgets with provisional 64 MiB total and 32 MiB custom defaults. The total applies to automatic covers when the quota-aware release is deployed. The preactivation check verifies effective budgets, binary logging compatibility and the quota schema. Staging still needs current Hostinger capacity and worker evidence, separate owner approval, a verified backup and isolated restore, and a controlled migration. [Custom covers](docs/TIER_LISTS_DESIGN.md#custom-covers) · [Activation gates](docs/DEPLOYMENT.md#custom-tier-list-cover-activation)

## Account and Library reliability

PHP sessions and CSRF protect private state. Password changes revoke older sessions through the migration 012 session version. Private work stays account-scoped, including legacy import continuations. Library loading and retry are independent of sign-in. Deferred Remove/Undo keeps memberships intact until deletion commits, then reconciles open Custom Lists. [Account and Library contracts](docs/DEVELOPMENT.md#account-and-library-reliability) · [Removal and Undo](docs/LIBRARY_REMOVE_UNDO.md)

The Account Recovery review candidate adds opt-in verification for existing accounts and recovery for verified addresses. Migration 014 preserves current sign-in and session versions. The feature ships disabled and uses fake mail for local acceptance. Staging delivery and email-first registration are separate follow-ups. [Account recovery](docs/DEVELOPMENT.md#account-recovery-and-email-verification)

## Search, navigation and caching

Desktop navigation is Discover, Library, Lists and Community, with Home on the logo. Mobile adds Home to the same destinations in its bottom bar. Lists opens My Lists at `/lists`, with Custom Lists preselected and a Tier Lists tab at `/tier-lists` when enabled. Each type retains its own creation flow, details, editor and sharing links. [Navigation and Lists hub](docs/DEVELOPMENT.md#navigation-and-lists-hub)

TMDb and RAWG use PHP. Google Books discovery runs in the browser, with separate server-side save/detail resolution. Movies is the Discover default. Books defaults to Open Library when its frontend flag is enabled, otherwise Google Books. Explicit provider choices take precedence. Open Library uses trusted exact-Edition identities and fail-closed shared MySQL admission. Public caches are bounded and held in memory. Private return and cache state stay account-scoped. [Discover state](docs/DISCOVER_PROVIDER_STATE.md) · [Edition integration](docs/OPEN_LIBRARY_LIBRARY_INTEGRATION.md) · [MySQL budget](docs/OPEN_LIBRARY_MYSQL_BUDGET.md)

## Release readiness

Public launch still requires credential quota and reset-window evidence, sanitized account quota distributions, and Hostinger client-IP, worker, connection and contention checks. Account recovery and email verification are planned for provisional #39. Account deletion and export, Tier Lists physical-device and screen-reader acceptance, and MySQL 8 verification remain open. [Resource protection verification](docs/DEPLOYMENT.md#resource-protection-release-verification) · [Public release checklist](docs/DEPLOYMENT.md#public-release-checklist)
