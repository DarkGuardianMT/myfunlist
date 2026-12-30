# MyFunList project context

MyFunList tracks books, movies, TV and games in a private account Library. Custom Lists organize Library entries. Tier Lists rank Library, Discover and board-scoped manual entries.

## Current staging release

Hostinger staging deployed [PR #53](https://github.com/DarkGuardianMT/myfunlist/pull/53) at `0493a85fdda14475bfc4048159c0af94ef5aa636`. The third deployment attempt passed, and the owner confirmed Home, Discover and API health. The schema remains at 015. Both IGDB switches default off. Effective staging switch settings require separate verification. [Rollout record](docs/PROJECT_HISTORY.md#account-isolation-and-csrf-recovery-staging-release--30-december-2026)

The [last schema rollout](docs/PROJECT_HISTORY.md#email-first-registration-staging-release--18-december-2026) verified a fresh backup against the separately pinned managed restore database. Cleanup left the restore target empty with its original scoped login. Recheck both targets before any future migration. [Managed restore procedure](docs/STAGING_MIGRATION_014.md#managed-restore-target) · [Additive migrations](docs/STAGING_ADDITIVE_MIGRATIONS.md)

## Development sequence

| Last verified state | Work |
| --- | --- |
| Deployed | Provider protection, navigation, auth continuity, private custom covers and Library removal diagnostics (#33–37). [Removal and Undo](docs/LIBRARY_REMOVE_UNDO.md) |
| Deployed, delivery and registration off | Account Recovery, Resend worker and email-first signup (#38–46). Existing sign-in remains available. [Mail operations](docs/DEPLOYMENT.md#account-recovery-mail) |
| Staging trial enabled | [Netherlands cinema](https://github.com/DarkGuardianMT/myfunlist/pull/47) shows three movies on Home and up to ten in idle Movies Discover. [Activation checks](docs/DEPLOYMENT.md#netherlands-cinema-pilot) |
| Deployed | [Library Statistics v1](https://github.com/DarkGuardianMT/myfunlist/pull/48) counts the entire signed-in collection by type and status, regardless of filters. Only rated items contribute to the average out of 10. Pending removals count until deletion succeeds. |
| Deployed | [Discover All](https://github.com/DarkGuardianMT/myfunlist/pull/49) and [search previews](https://github.com/DarkGuardianMT/myfunlist/pull/50). [Search and return behavior](docs/DISCOVER_PROVIDER_STATE.md#all-media-search) |
| Deployed | [IGDB Games compatibility](docs/DEVELOPMENT.md#igdb-games-pilot) includes gated search, exact-ID detail and existing-record readers. The deployed UI offers RAWG in Games. |
| Deployed | [IGDB Games selection and saves](docs/PROJECT_HISTORY.md#igdb-games-selection-and-saves-candidate) adds explicit catalogue choice and exact Library saves for allowlisted accounts, with shared portrait game cards. |
| Deployed | [Account isolation and CSRF recovery](docs/DEVELOPMENT.md#account-and-library-reliability) binds private requests to the active account and recovers rejected CSRF tokens on manual retry. |
| Review candidate | [Tier List draft protection](docs/TIER_LISTS_DESIGN.md#phase-5-authenticated-frontend-integration) confirms dirty logout and holds one hidden draft in the current tab for account- and revision-checked recovery. |

Pilot activation requires separate approval and rights, retention and hosting verification. [Worker fixture and browser CI follow-up](docs/PROJECT_HISTORY.md#pr-35-independent-review-and-performance-follow-up) · [Independent reviews and deferred work](docs/PROJECT_HISTORY.md#independent-project-reviews--3-december-2026)

## Architecture and data boundaries

- Vue 3, Vue Router, Vite, JavaScript and plain CSS live in `src/`. The frontend calls the same-origin `/api/v1` on staging and uses Vite's PHP proxy locally. Only `backend/public/` is PHP web-facing.
- PHP 8.2+, PDO and MySQL/MariaDB serve a JSON REST API. Shared provider metadata is keyed by source, media type and source ID. Personal tracking is account-owned, and Custom List memberships refer to `userMedia.id`. API IDs are opaque strings. [API contracts](docs/DEVELOPMENT.md#api-conventions)
- Tier Lists use revision-checked aggregate saves and in-memory drafts. PNG export uses the current draft. Automatic covers use the saved revision and bounded storage. List visibility, share tokens, opt-in public profiles and Community discovery have distinct ownership and visibility checks. [Tier Lists](docs/TIER_LISTS_DESIGN.md) · [Sharing](docs/DEVELOPMENT.md#list-sharing) · [Community](docs/DEVELOPMENT.md#community-discovery)
- PR #36 adds owner-only PNG covers with a default-off upload switch and preserves owner removal when uploads are paused. Migration 013 supports atomic global PNG budgets with provisional 64 MiB total and 32 MiB custom defaults. The quota-aware staging release applies the total to automatic covers. The preactivation check verifies effective budgets, binary logging compatibility and the quota schema. [Custom covers](docs/TIER_LISTS_DESIGN.md#custom-covers) · [Activation gates](docs/DEPLOYMENT.md#custom-tier-list-cover-activation)

## Account and Library reliability

PHP sessions and CSRF protect private state. Password changes revoke older sessions through the migration 012 session version. Private work stays account-scoped, including legacy import continuations. Library loading and retry are independent of sign-in. Deferred Remove/Undo keeps memberships intact until deletion commits, then reconciles open Custom Lists. A failed DELETE response can follow a committed removal. Reconcile uncertain outcomes with a fresh read before another write. [Account and Library contracts](docs/DEVELOPMENT.md#account-and-library-reliability) · [Removal and Undo](docs/LIBRARY_REMOVE_UNDO.md)

Account Recovery adds opt-in verification for existing accounts and recovery for verified addresses. Migration 014 ran on staging and preserved existing accounts, sessions and application data. The Resend CLI supports manual delivery and opt-in scheduling, and a restricted test mode works before a custom sending domain is available. The email-first registration release applied migration 015 and requires mailbox proof before creating any new account. Signup, recovery, delivery and scheduling remain disabled on staging. Live sender verification and feature activation require separate approval. [Email-first registration](docs/DEVELOPMENT.md#email-first-registration) · [Mail operations](docs/DEPLOYMENT.md#account-recovery-mail)

## Search, navigation and caching

Desktop navigation is Discover, Library, Lists and Community, with Home on the logo. Mobile adds Home to the same destinations in its bottom bar. Lists opens My Lists at `/lists`, with Custom Lists preselected and a Tier Lists tab at `/tier-lists` when enabled. Each type retains its own creation flow, details, editor and sharing links. [Navigation and Lists hub](docs/DEVELOPMENT.md#navigation-and-lists-hub)

TMDb and RAWG use PHP. Google Books discovery runs in the browser, with separate server-side save/detail resolution. Movies is the Discover default. Books defaults to Open Library when its frontend flag is enabled, otherwise Google Books. Explicit provider choices take precedence. Open Library uses trusted exact-Edition identities and fail-closed shared MySQL admission. Browser caches for public results are bounded and held in memory. Private return and cache state stay account-scoped. [Discover state](docs/DISCOVER_PROVIDER_STATE.md) · [Edition integration](docs/OPEN_LIBRARY_LIBRARY_INTEGRATION.md) · [MySQL budget](docs/OPEN_LIBRARY_MYSQL_BUDGET.md)

Discover All groups results by media type and displays each group as it finishes. It uses the selected book catalogue and existing provider requests. Separate retries recover failed groups. Changing the book catalogue preserves the input and waits for another submission. [All search behavior](docs/DISCOVER_PROVIDER_STATE.md#all-media-search)

[Search preview](docs/DISCOVER_PROVIDER_STATE.md#search-preview) shows up to five matches after three trimmed characters. Only Movies and TV can start live previews after 450 ms, sharing one in-flight slot and two automatic starts per rolling minute. All, RAWG Games and Google Books preview cached matches. Open Library and IGDB require submission. Previews never retry automatically.

The candidate gates IGDB search and exact Library saves on the server allowlist. Authorized users can place their saved IGDB items on a Tier List. Imports and direct board preparation stay closed. Public display has a separate gate and defaults to neutral content. Both PNG renderers replace IGDB items and boards containing them skip automatic cover uploads. Preserve compatible readers when disabling discovery. [Operational limits and rollback](docs/DEVELOPMENT.md#igdb-games-pilot)

Home and idle Movies Discover share a single bounded Netherlands Now Playing snapshot when the pilot is enabled. Its private filesystem cache refreshes on demand after 24 hours through existing TMDB admission and can serve a snapshot up to 48 hours old. Ranking uses TMDB popularity within the Dutch theatrical selection. Full web-worker coverage and credential headroom remain open for public release. Library status stays account-scoped. [Cache and activation](docs/DEPLOYMENT.md#netherlands-cinema-pilot)

## Release readiness

Public launch still requires credential quota and reset-window evidence, sanitized account quota distributions, and Hostinger client-IP, worker, connection and contention checks. Account Recovery activation and mail delivery require separate verification and approval. Account deletion and export, Tier Lists physical-device and screen-reader acceptance, and MySQL 8 verification remain open. [Resource protection verification](docs/DEPLOYMENT.md#resource-protection-release-verification) · [Public release checklist](docs/DEPLOYMENT.md#public-release-checklist)
