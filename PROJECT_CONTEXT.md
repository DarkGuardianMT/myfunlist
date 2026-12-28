# MyFunList project context

MyFunList tracks books, movies, TV and games in a private account Library. Custom Lists organize Library entries. Tier Lists rank Library, Discover and board-scoped manual entries.

## Current staging release

Hostinger staging released `6f57835e99177e0a58673d7fceb45dd04c786e91` on 18 December 2026. The frontend and API served the same release SHA over HTTPS, and the migration ledger was verified through 015. Signup, Account Recovery, mail delivery and scheduling stayed disabled. The rollout verified a private backup by restoring it to the separately pinned managed database. The restore database was emptied and its original scoped login was verified for future drills. [Release evidence](docs/PROJECT_HISTORY.md#email-first-registration-staging-release--18-december-2026) · [Managed restore procedure](docs/STAGING_MIGRATION_014.md#managed-restore-target)

## Development sequence

| State | Work |
| --- | --- |
| Completed | Provider & Resource Protection ([PR #33](https://github.com/DarkGuardianMT/myfunlist/pull/33)), Navigation & Lists Hub ([PR #34](https://github.com/DarkGuardianMT/myfunlist/pull/34)), UI/UX Refinement & Auth Continuity ([PR #35](https://github.com/DarkGuardianMT/myfunlist/pull/35)) |
| Staging verified | Custom Tier List Covers ([PR #36](https://github.com/DarkGuardianMT/myfunlist/pull/36)) and Account Recovery schema ([PR #38](https://github.com/DarkGuardianMT/myfunlist/pull/38)) |
| Pilot candidate | Discover Top Lists starts with TMDB's Netherlands Now Playing list. [Activation gate](docs/DEPLOYMENT.md#netherlands-cinema-pilot) |
| Review candidate | Library Statistics v1 adds a personal overview to the Library page. [Scope and calculation](docs/PROJECT_HISTORY.md#library-statistics-v1-review-candidate) |
| Completed | Discover All searches Movies, TV Shows, Books and Games from one submission ([PR #49](https://github.com/DarkGuardianMT/myfunlist/pull/49)). [Search and return behavior](docs/DISCOVER_PROVIDER_STATE.md#all-media-search) |
| Review candidate | Discover previews recent matches while typing and permits a small number of debounced Movies and TV searches. [Preview behavior and budget](docs/DISCOVER_PROVIDER_STATE.md#search-preview) |
| Review candidate | [IGDB Games compatibility](docs/DEVELOPMENT.md#igdb-games-pilot) adds restricted reads and saved-record support. Both switches default off. RAWG remains the Games default. |
| Then | Performance & Code Quality ([worker fixture and risk-based browser CI follow-up](docs/PROJECT_HISTORY.md#pr-35-independent-review-and-performance-follow-up)) |

Future PR numbers are provisional. Credential-specific longer-window budgets and host capacity require release evidence. [Resource protections](docs/DEVELOPMENT.md#resource-protection) · [Independent reviews and deferred work](docs/PROJECT_HISTORY.md#independent-project-reviews--3-december-2026)

## Architecture and data boundaries

- Vue 3, Vue Router, Vite, JavaScript and plain CSS live in `src/`. The frontend calls the same-origin `/api/v1` on staging and uses Vite's PHP proxy locally. Only `backend/public/` is PHP web-facing.
- PHP 8.2+, PDO and MySQL/MariaDB serve a JSON REST API. Shared provider metadata is keyed by source, media type and source ID. Personal tracking is account-owned, and Custom List memberships refer to `userMedia.id`. API IDs are opaque strings. [API contracts](docs/DEVELOPMENT.md#api-conventions)
- Tier Lists use revision-checked aggregate saves and in-memory drafts. PNG export uses the current draft. Automatic covers use the saved revision and bounded storage. List visibility, share tokens, opt-in public profiles and Community discovery have distinct ownership and visibility checks. [Tier Lists](docs/TIER_LISTS_DESIGN.md) · [Sharing](docs/DEVELOPMENT.md#list-sharing) · [Community](docs/DEVELOPMENT.md#community-discovery)
- PR #36 adds owner-only PNG covers with a default-off upload switch and preserves owner removal when uploads are paused. Migration 013 supports atomic global PNG budgets with provisional 64 MiB total and 32 MiB custom defaults. The quota-aware staging release applies the total to automatic covers. The preactivation check verifies effective budgets, binary logging compatibility and the quota schema. [Custom covers](docs/TIER_LISTS_DESIGN.md#custom-covers) · [Activation gates](docs/DEPLOYMENT.md#custom-tier-list-cover-activation)

## Account and Library reliability

PHP sessions and CSRF protect private state. Password changes revoke older sessions through the migration 012 session version. Private work stays account-scoped, including legacy import continuations. Library loading and retry are independent of sign-in. Deferred Remove/Undo keeps memberships intact until deletion commits, then reconciles open Custom Lists. [Account and Library contracts](docs/DEVELOPMENT.md#account-and-library-reliability) · [Removal and Undo](docs/LIBRARY_REMOVE_UNDO.md)

Account Recovery adds opt-in verification for existing accounts and recovery for verified addresses. Migration 014 ran on staging and preserved existing accounts, sessions and application data. The Resend CLI supports manual delivery and opt-in scheduling, and a restricted test mode works before a custom sending domain is available. The email-first registration release applied migration 015 and requires mailbox proof before creating any new account. Signup, recovery, delivery and scheduling remain disabled on staging. Live sender verification and feature activation require separate approval. [Email-first registration](docs/DEVELOPMENT.md#email-first-registration) · [Mail operations](docs/DEPLOYMENT.md#account-recovery-mail)

## Search, navigation and caching

Desktop navigation is Discover, Library, Lists and Community, with Home on the logo. Mobile adds Home to the same destinations in its bottom bar. Lists opens My Lists at `/lists`, with Custom Lists preselected and a Tier Lists tab at `/tier-lists` when enabled. Each type retains its own creation flow, details, editor and sharing links. [Navigation and Lists hub](docs/DEVELOPMENT.md#navigation-and-lists-hub)

TMDb and RAWG use PHP. Google Books discovery runs in the browser, with separate server-side save/detail resolution. Movies is the Discover default. Books defaults to Open Library when its frontend flag is enabled, otherwise Google Books. Explicit provider choices take precedence. Open Library uses trusted exact-Edition identities and fail-closed shared MySQL admission. Browser caches for public results are bounded and held in memory. Private return and cache state stay account-scoped. [Discover state](docs/DISCOVER_PROVIDER_STATE.md) · [Edition integration](docs/OPEN_LIBRARY_LIBRARY_INTEGRATION.md) · [MySQL budget](docs/OPEN_LIBRARY_MYSQL_BUDGET.md)

Discover All groups results by media type and displays each group as it finishes. It uses the selected book catalogue and existing provider requests. Separate retries recover failed groups. [All search behavior](docs/DISCOVER_PROVIDER_STATE.md#all-media-search)

Home and idle Movies Discover share a single bounded Netherlands Now Playing snapshot when the pilot is enabled. Its private filesystem cache refreshes on demand after 24 hours through existing TMDB admission. Library status stays account-scoped. [Cache and activation](docs/DEPLOYMENT.md#netherlands-cinema-pilot)

## Release readiness

Public launch still requires credential quota and reset-window evidence, sanitized account quota distributions, and Hostinger client-IP, worker, connection and contention checks. Account Recovery activation and mail delivery require separate verification and approval. Account deletion and export, Tier Lists physical-device and screen-reader acceptance, and MySQL 8 verification remain open. [Resource protection verification](docs/DEPLOYMENT.md#resource-protection-release-verification) · [Public release checklist](docs/DEPLOYMENT.md#public-release-checklist)
