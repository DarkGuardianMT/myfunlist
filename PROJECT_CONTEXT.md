# MyFunList project context

MyFunList tracks books, movies, TV shows and games in a private account Library. Users organize saved entries in Custom Lists and rank media on separate Tier List boards. Public sharing and social features remain future work.

## Current staging release

[Hostinger staging](https://lightcyan-snake-955164.hostingersite.com) runs PR #21 at `015902e3fd7e94017ace5ff3ec710b14f52d4f32`. Migration 007 preceded the squash merge. Both Tier Lists gates are enabled, and authenticated HTTPS smoke passed for custom media, ordering and Library independence. Public launch at the planned domain `myfunlist.app` remains a separate decision. [Release and verification record](docs/PROJECT_HISTORY.md#tier-lists-custom-media-staging-release--29-november-2026)

## Architecture and data

- Vue 3, Vue Router, Vite, JavaScript and plain CSS live in `src/`. Shared composables manage application state. The frontend and staging API use relative same-origin `/api/v1` requests. Local Vite proxies them to the PHP development server.
- The plain PHP 8.2+ REST API uses Composer, PDO and MySQL/MariaDB. Only `backend/public/` is PHP web-facing. Controllers, services, repositories and provider adapters separate HTTP concerns from persistence and provider I/O. API IDs are opaque strings. Success uses a `data` envelope except 204, and errors use `error`. [Development and API guide](docs/DEVELOPMENT.md)
- `media` holds normalized provider metadata with unique `(source, media_type, source_id)`. The frontend canonical key is `source:mediaType:sourceId`. TMDb movie and TV IDs stay distinct. Personal `user_media` rows hold status and optional 0.5–10 half-point ratings. List membership refers to the private `userMedia.id`. Provider detail metadata and personal tracking stay separate. Database and PDO timestamps use UTC.
- `tier_lists`, `tier_list_tiers` and `tier_list_items` store owned boards, lanes and placements. Migration 007 adds board-scoped UUIDs and custom metadata to placements. The existing revision-checked aggregate Save persists mixed ordering and metadata in one transaction. [Tier Lists contract](docs/TIER_LISTS_DESIGN.md#custom-media)

## Account features and security

- Registration, login, logout, Profile, display-name edits and password changes use native PHP sessions. HttpOnly, SameSite=Lax cookies use Secure `__Host-myfunlist_session` on staging/production and a separate loopback development cookie. Mutations require session-bound CSRF. Registration, login and password changes rotate the current session and token. Ownership comes from the authenticated user. Account changes and expiry clear private frontend state and reject late responses. [Session and hosting requirements](docs/DEPLOYMENT.md)
- Library and Detail share tracking controls and an eight-second deferred Remove/Undo flow. Undo leaves the original Library entry and list memberships intact. Custom Lists use paged, account-scoped membership checks before enabling Add. Legacy browser data is an explicit import source. [Library Undo](docs/LIBRARY_REMOVE_UNDO.md) · [Custom List API](docs/DEVELOPMENT.md#custom-lists)
- Tier Lists support My Library, Discover and Manual Add for all four media types, including web novels as books. Custom entries support an optional year and HTTPS cover URL, metadata edits, Move, desktop drag and removal. They stay on one board, outside the shared catalogue and Library. Browsers load custom covers directly with no referrer and fall back when unavailable. The editor retains dirty drafts on revision conflicts, and drafts stay in memory. [Custom media behavior](docs/TIER_LISTS_DESIGN.md#custom-media)
- Durable abuse limits use HMACed subjects and server-observed `REMOTE_ADDR`. Limiter storage or configuration failure returns 503, and exhaustion returns 429 with `Retry-After`. Forwarded headers are not trusted automatically. Provider credentials stay on the server except the restricted browser Google Books key. [Rate-limit policies](backend/config/rate_limits.php)

## Search, navigation and caching

- TMDb handles movies/TV and RAWG handles games through PHP. Google Books discovery runs in the browser, with independent backend resolution for saved metadata and detail. Provider search results stay separate. Preserve provider attribution and canonical identities. Public Detail serves provider metadata without exposing account membership, status or rating.
- Movies is the default Discover category. Books defaults to Open Library when `VITE_OPEN_LIBRARY_DISCOVER_ENABLED=true` and to Google Books otherwise. Explicit provider choices take precedence. The backend pilot defaults to off. With the pilot enabled, the private public-access switch selects public discovery or tester-only access. The staging deployment checks its configured access mode. [Discover state](docs/DISCOVER_PROVIDER_STATE.md) · [Open Library access](docs/OPEN_LIBRARY_PUBLIC_ACCESS.md)
- Open Library searches Works and previews selected Editions. Save requires an eligible exact Edition ID from a trusted search snapshot or the persisted catalogue. Expired snapshots require explicit renewed search. Persisted Edition Detail reads the saved snapshot. Migration 005 keeps admission, cache and reservations in shared InnoDB storage. Provider I/O runs after the reservation transaction commits, with fail-closed limits and no automatic takeover of an uncertain reservation. [Edition integration](docs/OPEN_LIBRARY_LIBRARY_INTEGRATION.md) · [MySQL budget](docs/OPEN_LIBRARY_MYSQL_BUDGET.md)
- Discover preserves browsing snapshots and submitted URL context. A new explicit Home search takes precedence over an old Discover draft. Detail Back uses internal navigation context, and private return state clears on account changes. Public result and detail caches are bounded, in-memory and deduplicate requests. Private Library/List state stays account-scoped. [Navigation and snapshots](docs/DISCOVER_PROVIDER_STATE.md)
- The Cinematic UI uses artwork-first cards, Dark by default, a Light companion theme and responsive navigation. Library offers Comfortable, Compact and List views. [Design system](docs/UI_DESIGN_SYSTEM.md)

## Workflow and remaining scope

Choose verification by risk under [AGENTS.md](AGENTS.md). Local setup uses Node.js 24.15+, PHP 8.2+, Composer and MySQL/MariaDB. Browser QA is a separate, isolated headless check. Database-writing tests require the disposable loopback `myfunlist_test` database and explicit testing environment. [Development](docs/DEVELOPMENT.md) · [Headless UI QA](docs/HEADLESS_UI_QA.md)

Pushes to `main` trigger staging CI and deployment. Migrations are deliberate CLI operations with target verification and a private backup. Review-branch work, merge, deployment and deletion follow the approval rules in [AGENTS.md](AGENTS.md). [Deployment](docs/DEPLOYMENT.md)

Public launch still needs the security and operations checks in the [release checklist](docs/DEPLOYMENT.md#public-release-checklist). Deferred items include account recovery and email changes, public profiles, shared lists, social features, season-level tracking and provider resynchronization. Tier Lists physical-device/screen-reader acceptance and MySQL 8 verification remain separate work. Earlier releases, UI audits and the full previous context are indexed in [Project history](docs/PROJECT_HISTORY.md).
