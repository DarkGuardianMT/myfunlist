# Tier Lists prototype design

The owner approved the prototype design after independent code and visual review. The separate development-only Vue entry still runs with fictional records, local artwork and in-memory boards. Reloading restores its sample boards. The authenticated frontend uses the same design. [PR #16 at `9d8c1d8`](https://github.com/DarkGuardianMT/myfunlist/commit/9d8c1d8682da20b17879bdc21602bae524c82002) · [Authenticated frontend](#phase-5-authenticated-frontend-integration)

Run `npm run test:ui:server` and open the [local preview](http://127.0.0.1:4179/prototypes/tier-lists/). Its dedicated loopback configuration has no API proxy and keeps the Open Library build flag disabled. See the [preview entry](../prototypes/tier-lists/main.js), [board operations](../prototypes/tier-lists/board.js) and [headless QA setup](HEADLESS_UI_QA.md).

## Approved prototype UX

| Area | Reviewed design |
| --- | --- |
| Standalone navigation | Tier Lists gets its own overview, creation and board editor. The proposed desktop navigation is Home, Discover, Library, Lists, Tier Lists and Profile. The five-slot mobile proposal is Home, Discover, Library, Lists and Tier Lists, with Profile and Log in discoverable from the header account menu. Confirm findability on physical devices before activating production navigation. |
| Boards | A user can have multiple independent boards. Each has a title, optional description and an allowed-media selection. Movies, TV shows, books and games can share a board. All four are selected by default, and creation requires at least one. The overview shows ranked artwork previews, counts, and empty, loading and failure examples. |
| Tiers | New boards start with **S, A, B, C and D**, followed by Unranked. Ranked tiers support editing names, moving them up or down, adding and removing tiers, and selecting Lime, Amber, Coral, Teal, Violet or Slate. The prototype allows one to twelve ranked tiers. The full production limits still need a decision. |
| Media cards | Every card shows artwork, a visible title directly below it and a written media-type indicator. The same board card design applies to ranked and Unranked items. It uses a 2:3 artwork well, contain-fit landscape game artwork, and a same-size fallback when art is missing. The board shows up to three title lines and aligns Move buttons within each row. The full title remains available to assistive technology and appears in the Move dialog. Picker titles wrap without that limit. |
| Media pickers | **My Library** searches and filters items already in the user's Library. **Discover** searches by category and can add a result directly to the board. Both pickers show artwork, title and type, respect the board's allowed types, and indicate existing board membership. Discover also shows provider information. Tier List membership is independent of Library membership. Adding or removing a board item never writes to the Library. |
| Unranked | New selections appear in this reserved lane. It can be ordered and used as a destination, and always follows the ranked tiers. Removing a populated tier requires confirmation and appends its items to Unranked in their existing order. |
| Movement | The six-dot grip supports desktop dragging to another tier or position. **Move** opens the full title, destination and placement controls by click, keyboard or tap, and also offers removal from the board. Cancelling restores trigger focus. Moving returns focus to the item and announces its new tier and position. |
| Explicit Save | Edits apply immediately to the draft. Save updates the in-memory snapshot and shows progress, success, or an error with retry. The draft survives simulated failure. In-app departure from a dirty board prompts the user to keep editing or discard changes. |

The layout follows the [Cinematic design system](UI_DESIGN_SYSTEM.md) in Light and Dark. Desktop and tablet use a distinct tinted tier rail with stronger accents, prominent short ranks and smaller type for names that need to wrap. Phones stack the heading above the cards, with two columns at 320px and three when space allows at 390px. The poster ratio stays consistent, and the sticky Save/status strip and fixed bottom navigation leave room to scroll to remaining actions. Pickers and tier settings use a full-screen dialog on phones. **Jump to tier** makes the long board navigable. The prototype tested 100 cards, including 82 in one tier, without adding virtualization.

## Phase 3 backend review candidate

Phase 3 introduced authenticated persistence for media already in the shared catalogue. The prototype remains a separate development entry.

### Schema and ownership

[Migration 006](../backend/database/migrations/006_create_tier_lists.php) adds three InnoDB tables through the existing manual migration runner.

| Table | Contract |
| --- | --- |
| `tier_lists` | One `users.id` owner, title, nullable description, nonempty allowed-media set, positive revision and UTC timestamps. The owner index serves board lookup and pagination. Optional creation keys are unique per owner and store a hash of the normalized create settings. |
| `tier_list_tiers` | Board-scoped key and unique position. Ranked positions are 0–11. The reserved `unranked` row uses position 12, name Unranked and color Slate. Palette checks allow Lime, Amber, Coral, Teal, Violet and Slate. |
| `tier_list_items` | Unique `(list_id, media_id)` membership and unique position within a lane. A composite `(list_id, tier_key)` foreign key binds every item to a tier on its own board. Media references use the shared `media.id` with `ON DELETE RESTRICT`. |

Deleting a user cascades through their boards, tiers and memberships. Deleting a board removes its tiers and memberships and preserves the shared catalogue. Library removal affects `user_media` and its existing Custom List memberships. Tier Lists have an independent relationship to `media`. [Shared catalogue and Library schema](../backend/database/migrations/001_create_core_schema.php) · [Custom Lists schema](../backend/database/migrations/003_create_custom_lists.php)

### HTTP contract

The collection path is `/api/v1/tier-lists`. Routes use the existing same-origin session. POST, PUT and DELETE require `X-CSRF-Token` from that session and `Content-Type: application/json`. Successful JSON responses use a `data` envelope. All responses in the Tier Lists namespace use `Cache-Control: private, no-store`.

| Method and path | Request and successful response |
| --- | --- |
| `GET /api/v1/tier-lists` | Optional `beforeId` cursor. Returns `200` with `data.boards` and `data.nextCursor`. Boards are ordered by descending ID, 50 per page. Each summary contains `id`, `title`, `description`, `allowedTypes`, `revision`, `createdAt`, `updatedAt` and `itemCount`. |
| `POST /api/v1/tier-lists` | JSON `title`, optional `description` and optional `allowedTypes`. Returns `201` with the complete board at revision 1, including S/A/B/C/D and an empty Unranked lane. Omitted `allowedTypes` defaults to all four types. |
| `GET /api/v1/tier-lists/{id}` | Returns `200` with the complete ordered board. Board IDs are decimal strings. |
| `PUT /api/v1/tier-lists/{id}` | Replace the settings, ordered ranked tiers and ordered Unranked items using the current integer `revision`. Returns `200` with the persisted board and its incremented revision. |
| `DELETE /api/v1/tier-lists/{id}` | JSON with the current integer `revision` as the only field. Returns `204`. |

The complete board contains the summary fields through `updatedAt`, `tiers` and `unranked`. Each ranked tier has `key`, `name`, `color` and `items`. Returned provider items have `source`, `mediaType`, `sourceId`, the catalogue `title`, and nullable `artworkImage`. Timestamps are UTC ISO 8601 strings. Provider items in a request contain only the exact canonical identity. [Custom media fields](#custom-media)

```json
{
  "title": "Favorites",
  "description": null,
  "allowedTypes": ["movie", "tv", "book", "game"],
  "revision": 1,
  "tiers": [{"key": "s", "name": "S", "color": "Lime", "items": [{"source": "tmdb", "mediaType": "movie", "sourceId": "123"}]}],
  "unranked": []
}
```

Array order defines tiers and item positions. Each PUT supplies every kept tier and both ranked and Unranked placements. When a tier is dropped, previously ranked items that are absent from all submitted placements append to Unranked in their previous order. To intentionally remove one of those items in the same save, include its identity in optional `removedItems`. This field accepts only unplaced items from tiers dropped by that save. Items omitted from retained lanes leave the board. The resulting board must respect the allowed media types and item limit.

PUT and DELETE lock the owned board row before validating the revision. A successful save applies one transaction and increments the revision once. A stale valid save or delete returns `409 revision_conflict`. After an uncertain save, GET the board and compare its revision and contents before retrying. At the unsigned 32-bit revision ceiling, saves return `409 revision_exhausted`. The owner can still read or delete the board. Missing and foreign boards return the same `404 tier_list_not_found`. Anonymous requests on enabled routes return `401 unauthenticated`, and invalid write tokens return `403 invalid_csrf`.

POST accepts an optional `Idempotency-Key` header of 1–128 ASCII letters, digits, underscores or hyphens. A retry with the same owner, key and normalized settings returns `200` with the current snapshot of the existing board. Different settings for that key return `409 idempotency_conflict`. The key lasts for the lifetime of the board. Delete releases the key.

### Validation and catalogue scope

- Titles have 1–120 Unicode characters, descriptions have at most 1,000, and ranked tier names have 1–40. Text is trimmed. An empty optional description becomes `null`. Control characters are rejected, with tabs and line breaks allowed in descriptions.
- Boards require 1–12 ranked tiers and support up to 100 items across all lanes. Tier keys start with a lowercase ASCII letter and use up to 40 lowercase ASCII letters, digits, hyphens or underscores. Keys are unique within the board and `unranked` is reserved. Requests use the six palette names shown in the schema table.
- Types are a nonempty, distinct selection from `movie`, `tv`, `book`, `game`. Identities and provider/type pairs follow the existing rules. TMDb movie and TV IDs remain distinct. Source IDs are case-sensitive and Open Library accepts only exact Edition IDs (`OL…M`). A missing catalogue identity returns `422 unknown_media` with a generic `items` message. [Server media rules](../backend/src/Domain/MediaRules.php)
- POST, PUT and DELETE limit bodies to 8 KiB, 384 KiB and 4 KiB respectively. Malformed JSON or the wrong content type returns 400. A body above its limit returns `413 request_too_large`. Other validation failures return `422 validation_error` with safe field details. Internal errors use the existing generic response. Provider metadata, owner IDs and client-supplied positions are rejected.

### Rollout and remaining work

`TIER_LISTS_ENABLED` is a private PHP-side setting and defaults to disabled. Only the exact value `true` registers the routes. While disabled, the namespace returns a controlled `404 not_found` without starting a session, opening a database connection or accessing Tier Lists tables. The usual deployment can deliver the code with the setting disabled. Before any separately approved enablement, follow the backup and manual migration procedure, verify migration 006 and its three tables on the intended database, then verify that the PHP workers see the private setting. Disable the setting first for a rollback. [Test safeguards](DEVELOPMENT.md#database-and-http-tests) · [Backup and migration procedure](DEPLOYMENT.md#database-backup-and-rollback)

Board list, detail and Save use existing catalogue records without provider calls. [Phase 4 preparation](#phase-4-discover-catalogue-preparation) adds a separate endpoint for an explicit Discover selection.

### Backend verification

- PHP 8.2.12 syntax checks, Composer strict validation, database-independent API and provider suites, and the database safety suite passed. The 153 Tier Lists API assertions exercise the real router, session middleware and JSON parser with synthetic storage and request input.
- Full `composer test` passed from a clean snapshot without private provider settings, using disposable loopback MariaDB 10.4.32, `APP_ENV=testing` and `DB_DATABASE=myfunlist_test`. The initial run in the configured checkout stopped at a Library HTTP assertion. The clean rerun passed it. The 17 Tier Lists database assertions cover owner isolation, constraints, one winner for concurrent saves at the same revision, 100 ordered items, Library independence and cascades. Run the focused suite with `composer --working-dir=backend run test:tier-lists-mysql` after confirming the database safeguards. MySQL 8 was outside this test run.
- A separate 005-to-006 rehearsal preserved all seven preexisting data tables, including seeded Library and Custom List rows. All five Tier Lists routes returned 404 before migration with the feature disabled. The second migration run skipped the applied version.
- Windows `npm test` passed 417 tests with 13 existing Linux-only skips, and `npm run build` passed. There was no staging migration, enablement or live-browser validation for this branch.

## Phase 4 Discover catalogue preparation

`POST /api/v1/tier-lists/{id}/media/prepare` requires a session and `X-CSRF-Token`. Send an `application/json` object of at most 1 KiB with exactly `source`, `mediaType` and the case-sensitive `sourceId`. For example, `{"source":"tmdb","mediaType":"movie","sourceId":"123"}`. Successful new, reused and concurrent preparations all return `200` with `data` containing the same canonical identity, catalogue `title`, and nullable HTTPS `artworkImage`. Responses, including errors, use `Cache-Control: private, no-store`.

The server checks the owning account and the board's allowed types before catalogue or provider access. It reuses matching records and resolves missing TMDb movies and TV, RAWG games, and Google Books through the existing authoritative metadata resolvers. The short write transaction starts after resolution. It rechecks the board under a shared lock and the exact identity before inserting. A duplicate-key loser rolls back and reads the winner's committed record. Concurrent catalogue misses can each resolve metadata before either one commits. The endpoint stores at most one row per canonical identity, and TMDb movie and TV identities stay distinct.

Open Library preparation requires the existing enabled pilot and public or allowlisted tester access. A trusted persisted Edition can be reused without IP admission or an upstream request. A missing Edition uses the existing shared-budget readiness checks, IP admission and fresh, consistent trusted search snapshot. The exact `OL…M` Edition ID is required. A Work ID, ISBN or title cannot substitute for it. Expired or unusable snapshots return `409 edition_unavailable` without creating a record. The user should rerun the original search and explicitly inspect and select the Edition again. [Open Library Edition contracts](OPEN_LIBRARY_LIBRARY_INTEGRATION.md) · [Discovery access and rollout](OPEN_LIBRARY_PUBLIC_ACCESS.md)

The dedicated durable account policy admits 20 preparation requests per 60-second fixed window across the user's boards. Every authenticated, CSRF-valid attempt counts, including catalogue hits. This initial limit gives manual selection room for a burst while bounding provider calls and catalogue writes. The existing limiter sends `429 rate_limited` with `Retry-After` when exhausted and fails closed if its storage is unavailable. Open Library retains its separate admission controls. Existing Library, Discover and Open Library policies retain their current limits.

| Response | Meaning |
| --- | --- |
| `400 invalid_json` / `invalid_request` and `413 request_too_large` | Invalid JSON or content type, or a body over 1 KiB. |
| `401 unauthenticated` and `403 invalid_csrf` | Session or write token required. |
| `404 not_found` | The Tier Lists route is disabled, or the Open Library pilot is disabled for an Edition request. |
| `403 forbidden` | The Open Library pilot is restricted to testers and the current account is ineligible. |
| `404 tier_list_not_found` | The board is missing or belongs to another account. |
| `422 validation_error` | Unexpected fields, unsupported or invalid identity, or media type outside the board's allowed set. |
| `404 media_not_found` | The provider could not find the exact media. |
| `502 provider_error` | Invalid normalized provider data. |
| `503 provider_unavailable` / `provider_busy` | Missing credentials, temporary provider or trusted-cache unavailability, or contention. These responses carry retry guidance. Database and rate-limit storage errors use the service's generic errors. |

Successful preparation can create a shared catalogue record immediately, even if the user discards the draft. Existing catalogue-backed public detail can show that media, including Open Library's persisted Edition detail. It exposes no association with an account, board, draft or membership. Preparation creates neither Library nor Custom List membership and leaves the board, its placements and its revision unchanged. Only the aggregate PUT persists draft membership.

The [frontend integration](#phase-5-authenticated-frontend-integration) connects explicit selection to the local Unranked lane and keeps aggregate Save separate. Physical touch and screen-reader acceptance, public board quotas and write budgets, and MySQL 8 compatibility testing for MySQL-backed hosts remain rollout work.

Phase 4 verification passed 126 isolated preparation API assertions and 12 database preparation assertions, plus the existing API and provider suites and full `composer test`. The guarded loopback MariaDB 10.4.32 run used `APP_ENV=testing` and `DB_DATABASE=myfunlist_test`. Two synchronized processes returned the same committed catalogue record. A forced failure after insertion rolled the row back. The existing exact-Edition resolver rejected an expired synthetic snapshot and completed fresh and persisted reuse with upstream HTTP forbidden by the test double. The Windows unit suite passed 417 tests with 13 existing Linux-only skips. The production build, Composer validation and PHP syntax checks passed.

## Phase 5 authenticated frontend integration

`VITE_TIER_LISTS_ENABLED` is a build-time switch. The exact value `true` enables the private Tier Lists overview, create and editor routes, and shows the Tier Lists tab in My Lists. The primary Lists link always opens Custom Lists and stays active throughout the private Tier Lists flow. With the flag off, private Tier List URLs return to Custom Lists. The staging workflow opts into the enabled editor, and the separate PHP `TIER_LISTS_ENABLED` gate is configured per environment and defaults to off. [Navigation and Lists hub](DEVELOPMENT.md#navigation-and-lists-hub)

For isolated browser verification, set `MYFUNLIST_UI_TEST_TIER_LISTS=true` and run `npm run test:ui -- tests/ui/tierListsIntegration.spec.js`. The dedicated loopback Vite configuration reads neither private dotenv files nor provider credentials and forwards no API traffic. The Playwright fixture serves exact synthetic session, catalogue and API responses. An isolated test entry enables only the mocked Open Library component flow. Ordinary builds and ordinary headless smoke tests use their existing provider flags.

The authenticated route loads account-owned summaries and follows `nextCursor` with Load more. The overview shows the available summary fields and uses allowed media type labels as its visual cue. The overview API contains no artwork previews or Unranked count. Creation sends title, description and allowed types, then navigates to the server-created board with S–D and Unranked. An uncertain response keeps the original payload and idempotency key in memory for an explicit retry in the same session. After a full page reload, check the overview before creating the board again.

The editor keeps the last accepted server snapshot and an editable draft. Tier keys map to stable editor IDs and provider item payloads contain only `source`, `mediaType` and `sourceId`. The aggregate PUT sends the saved revision, ordered ranked and Unranked placements, and explicit `removedItems` for items discarded from deleted tiers. Removing a populated tier moves its cards to Unranked until the user changes or removes them. The editor enforces 12 ranked tiers and 100 board items. Deleting a clean board requires confirmation and sends the saved revision.

Save accepts the validated server snapshot and clears the dirty state. If the outcome is uncertain, one GET checks the current revision and ordered content. Only a matching next revision confirms the attempted save. An unchanged revision permits a manual retry with the original concurrency guard. Changed content keeps the draft and offers side-by-side comparison and an explicit discard and reload action. A confirmed revision conflict always keeps the draft until that user action. Deleted boards show a controlled unavailable message, and rate limits show the server’s retry interval.

My Library is read-only in the picker and adds an existing card directly to the local draft. Discover searches the existing TMDb, RAWG, Google Books and optionally Open Library services. Only an explicit selection prepares an exact catalogue identity. The card enters Unranked after a matching successful response. Discover preparation uses the saved board’s allowed types as well as the draft’s restrictions. Save added media-type permissions before using those types in Discover.

Open Library search asks the server to authorize each explicit picker search. The picker displays valid exact Editions, blocks ambiguous or unavailable Editions and supports renewed search after `edition_unavailable`. Renewal uses the previously submitted query, honors cooldowns, and leaves selection to the user. Provider requests, catalogue preparation and board Save are separate actions.

Account and board changes invalidate pending responses. Closing the picker prevents a late preparation response from entering the draft. The editor confirms departure with unsaved changes. Logout through the account menu or Profile navigates through the same guard before sending the logout request. Keep editing preserves the session and draft. A Back attempt while the logout dialog is open leaves the decision with that dialog. If a protected operation is active, logout explains the block and requires another click after it finishes. A held draft is cleared on successful logout or when the logout endpoint confirms that the initiating session has ended. Network, server and CSRF failures keep the held draft available.

Session expiry immediately clears private views and in-flight editor state. A dirty board leaves one hidden copy in current-tab memory with the account ID, board ID and last saved revision. Draft content stays out of browser storage, URLs and logs. Reloading or closing the tab loses this copy. Signing in as a different account or choosing Discard draft clears it permanently.

After signing in to the same account, open the board or choose **Continue unsaved draft**. Other boards are read-only and creation is paused until the user continues or discards the held draft, including when opening a board or creation route directly. A second expiry while browsing keeps the original copy.

Recovery uses a fresh, account-bound owner read. The original revision restores the unsaved draft. The exact canonical draft at the next revision confirms the save. Other revisions open the existing comparison flow and block Save until the user discards the draft and loads the server version. An unavailable board exposes only a generic message and a discard action. A further 401 leaves the draft hidden for the next sign-in, and transient read failures leave it available for retry. Recovery performs reads only and never replays writes.

Phase 5 verification passed 16 focused unit tests, 433 full unit tests with 13 existing Windows platform skips, both build variants, and the database-independent PHP provider, API and safety suites. The headless review exercised the gated shell with synthetic data and inspected both themes at 1440px, 768px, 390px and 320px. [Frontend QA results and screenshots](../qa/reviews/tier-lists-frontend-integration/report.md)

Staging activation and migration 006 followed this review. Independent live-browser, physical touch and screen-reader acceptance, board quotas and write budgets, and MySQL 8 compatibility remain separate work. [Staging activation record](PROJECT_HISTORY.md#tier-lists-staging-activation--22-november-2026)

## Custom media

Open **Add media** and choose **Manual Add**. Enter a title and a media type allowed on the draft board. Choose **Book** for a web novel. Year and cover are optional. The preview updates when you leave the cover field and falls back when the image is missing or cannot load. A new card goes to Unranked. Its Move dialog also offers **Edit metadata** and **Remove from board**. Use Move or desktop drag-and-drop to rank it, then use the board's **Save** to persist all changes. Edits and removals take effect on Save and follow the existing unsaved-draft and conflict recovery flows.

Custom cards use the existing authenticated, CSRF-protected aggregate `PUT /api/v1/tier-lists/{id}`. Include the complete custom card inline in a ranked tier or in `unranked`.

```json
{
  "source": "custom",
  "mediaType": "book",
  "sourceId": "57e31a84-5088-4fb4-b87d-20d811ddc45d",
  "title": "The Glass Orchard",
  "year": 2024,
  "artworkImage": null
}
```

- The client generates a lowercase UUID v4 for a new card. The identity is board-scoped and survives media-type edits. A matching UUID within the board updates its metadata. Keep the same UUID when moving or editing. The board rejects duplicate UUIDs even if their types differ. GET returns the same fields and canonicalizes omitted year and cover values to `null`.
- Titles are trimmed and must contain 1–200 Unicode characters without controls. Year, when present, is a JSON integer from 1 to 9999. Artwork URLs may be up to 2,048 ASCII characters and must use HTTPS with a DNS hostname and the standard port. IP literals, credentials, local hostnames and unsafe characters are rejected. The browser loads the image directly with no referrer. MyFunList does not verify the remote content, DNS resolution or availability, and its server makes no request to the image host.
- Omit a custom card to remove it from a retained tier or from Unranked. When dropping a tier and removing a card in the same save, supply its identity in `removedItems` using only `source`, `mediaType` and `sourceId`. Otherwise the existing rule retains it in Unranked. An uncertain Save compares metadata as well as identities and order.
- Migration 007 extends `tier_list_items`. Provider and custom entries use the same ordered positions and board-wide 100-item cap. Each row holds either a shared media foreign key or a private UUID and metadata. The existing owner-scoped board lock and revision protect both within one transaction. Tier and account deletion cascades through the placements. Custom entries have no Library membership, shared catalogue record, provider attachment or public Detail route. [Migration 007](../backend/database/migrations/007_add_tier_list_custom_media.php)

Staging applied migration 007 before PR #21 deployed. Other environments with Tier Lists enabled require the migration before this API is deployed. Follow the manual backup and migration procedure with separate release approval. Older backends cannot read saved custom cards and may drop them on board Save. Account for those writes in the rollback plan. [Staging release](PROJECT_HISTORY.md#tier-lists-custom-media-staging-release--29-november-2026) · [Database backup and rollback](DEPLOYMENT.md#database-backup-and-rollback) · [Local QA report](../qa/reviews/tier-lists-custom-media/report.md)

## PNG export

Use **Download PNG** in the editor to export the current draft in the active Light or Dark theme. The image includes the board title and description, every tier and Unranked, and the full names and covers of provider and custom cards in board order. It includes items outside the viewport. Export leaves the draft and Save state as they are.

The browser draws and downloads a single PNG. Covers that are absent, fail to load, time out or cannot be drawn because the image host restricts cross-origin access appear as placeholders with the card name still visible. Very tall boards scale down to fit the browser image allocation. Taking a PNG requires no API mutation, backend rendering or database change.

## Automatic covers

The owner editor renders a theme-neutral 960 × 540 PNG from the last confirmed saved ranking. It uses up to six lanes and ten artwork tiles per lane, prioritizes populated ranked lanes, and indicates overflow. Artwork uses credential-free cross-origin loading with no referrer, up to eight concurrent loads and a 6.5-second deadline. Missing or blocked images use title initials. TMDb thumbnails use the smaller image variant. The full-size download still uses the current draft and active theme.

A missing cover gets one automatic attempt when the owner opens the board or saves a new revision. A failed attempt leaves the saved board available and offers a manual retry. A saved revision with identical ranked and Unranked lane data retains its existing cover. A changed ranking removes the old cover in the Save transaction. Upload happens separately and checks the owner and revision under the board lock. A second upload for a revision that already has a cover returns the existing reference. Navigation and session changes cancel pending artwork work and prevent stale uploads. Existing boards get covers lazily during owner visits. Cards use their existing collage or placeholder while a cover is unavailable.

Migration 011 stores one cover record per board in InnoDB, with a server-generated opaque ID, mode, board revision, content hash, artwork credit sources and PNG bytes. The caps are 1 MiB per board and 50 combined automatic and custom covers per account. If the first automatic PNG exceeds 1 MiB, the browser reduces the detail of the rendered artwork and encodes the same 960 × 540 canvas once more. Boards without an accepted image use the card fallback. The automatic upload budget is 30 attempts per account per minute. PHP validates dimensions, the supported static 8-bit RGB/RGBA format, chunk checksums and pixel stream, then stores only the required image chunks. Board and account deletion cascade to the cover.

Owner and discovery responses include lightweight automatic cover references. The owner endpoint requires their session. The shared endpoint checks the current valid token and the board's current Unlisted or Public visibility. Public profile and Community discovery retain their existing Public profile and list eligibility checks. Sharing links work independently of profile visibility. Both download routes share a dedicated allowance of 180 requests per IP per minute before reading the image bytes. Cover downloads and rate-limit errors use `Cache-Control: private, no-store`. [API routes](DEVELOPMENT.md#tier-list-covers) · [Hosting requirements](DEPLOYMENT.md)

## Custom covers

The owner opens **Edit cover**, checks the current cover and selects a static JPEG, PNG or WebP of up to 10 MiB. The browser checks the format, animation markers and dimensions before decoding, with a ceiling of 16 million pixels and 8192 pixels per side. The editor supports pointer and touch framing, keyboard-operable position and zoom sliders, and a live 16:9 preview. It renders a 960 × 540 PNG and tries up to three lower-detail encodes if needed. The browser uploads only the processed PNG. The original, filename and image metadata are discarded.

The server validates the PNG independently, strips ancillary metadata, rejects animation and trailing bytes, and saves only the required PNG chunks. It generates the cover reference and hash and leaves the provider attribution empty. A replacement takes the same slot and commits with the board revision. Board edits preserve the custom cover across revisions. Reset removes the row and enables fresh automatic generation. Upload and reset leave draft edits intact. Older in-flight work fails its revision check after a replacement or reset.

The account can store 20 custom covers and 20 MiB of normalized custom PNG data within the combined 50-cover cap. Custom uploads have a durable admission budget of five attempts per fixed minute and 50 per UTC calendar day. Validly authenticated and CSRF-checked attempts count even when the image or revision is rejected. Reset has its own ten-attempt minute window. Automatic uploads and image downloads keep their existing budgets.

The global pilot budgets cover actual stored PNG bytes across accounts, with 64 MiB total and 32 MiB custom by default. A write checks the delta for each applicable budget, including the bytes removed by replacement or mode conversion. Account and board locks protect ownership, revision and per-account admission. A growing write then locks a single InnoDB row until commit on a dedicated, bounded-wait READ COMMITTED connection. The covering index of migration 013 lets it sum exact generated byte lengths without reading PNG payloads. A concurrent reset, deletion or net reduction can only make an admission decision conservative. Reductions and cascades free capacity directly because admission derives usage from current data. [Pilot configuration and thresholds](DEPLOYMENT.md#custom-tier-list-cover-activation)

Only the signed-in board owner can fetch the custom image or receive its reference. A valid shared link displays the existing fallback collage or placeholder. Public profiles and Community receive no custom cover reference, mode or source metadata. The private backend switch defaults off and controls uploads. Owners can still remove a custom cover through **Remove custom cover** while uploads are paused or storage is full. The server assigns cover mode by the upload route. The existing automatic route continues to accept the browser-rendered ranking PNG.

The uploader must have the necessary rights to use the image. Illegal content, sexually explicit material, graphic abuse, harassment and other content prohibited by the usage policy are forbidden. Image validation checks technical structure. Visual content is not automatically screened. Images remain within the application, and any enabling of public custom covers requires a separate moderation and release decision. [Hosting and operator procedure](DEPLOYMENT.md#custom-tier-list-cover-activation)

## Retained QA

These results come from the implementation and review at the approved commit. The documentation and evidence cleanup did not rerun them.

| Check | Historical result |
| --- | --- |
| `node --test tests/tierListPrototype.test.js` | 8 passed |
| `npm test` | 417 passed, 12 existing Windows platform skips, 0 failed |
| `npm run build` | Passed. The production output excluded the preview entry and synthetic fixtures. |
| `npm run test:ui -- tests/ui/tierListPrototype.spec.js --global-timeout=600000` | 15 passed, 9 intentional viewport/input skips, 0 failed. No unexpected network requests, HTTP failures, failed requests, console errors or page errors. |

- Node.js 24.22.1 and Playwright 1.64.1 ran isolated Chromium headless shell 156.0.8078.4 with synthetic fixtures and no live provider traffic. Captures covered **1440×900, 768×1024, 390×844 and 320×740** in both themes. The original run produced 64 images and retained 16. The refined run produced 72 images, and local QA inspected the 16 retained views at their original sizes.
- Refined views showed the fixed-size missing-cover card level with neighboring media, intact landscape game art, aligned Move actions, and the full title in a dialog at 320px. The bolder tier rail kept Unranked on one line, and the long tier name wrapped across whole words on the dense board. The six accents reached at least 3:1 against the tinted rail and heading text reached at least 4.5:1 in both measured themes. Headless interaction checks covered 44px controls, horizontal overflow, focus return, the desktop grip and the final Unranked action on the 100-item board.
- Original review resolved an ambiguous color label, a drag test that needed stepped pointer motion, and a Windows test server left behind after teardown. The refinement run corrected an overly broad `S` heading selector and a rail treatment that broke longer names mid-word. Final runs passed. The retained report records the nonblocking terminal warnings and test setup. Headless evidence does not establish physical-device or screen-reader acceptance, live provider behavior, staging deployment or independent live-browser results.

### Immutable evidence archive

The review snapshot retains the report and all 32 selected screenshots at `9d8c1d8682da20b17879bdc21602bae524c82002`. The full archive includes 16 original and 16 refined images. The original image blobs also match the first review commit. The owner’s local reports and screenshots archives contain byte-verified copies. [Full screenshot and report archive](https://github.com/DarkGuardianMT/myfunlist/tree/9d8c1d8682da20b17879bdc21602bae524c82002/qa/reviews/tier-list-ui-prototype) · [Original QA report with both screenshot indexes](https://github.com/DarkGuardianMT/myfunlist/blob/9d8c1d8682da20b17879bdc21602bae524c82002/qa/reviews/tier-list-ui-prototype/report.md)

- [Refined desktop editor](https://github.com/DarkGuardianMT/myfunlist/blob/9d8c1d8682da20b17879bdc21602bae524c82002/qa/reviews/tier-list-ui-prototype/desktop-1440-dark-refined-editor.png) · [390px Unranked](https://github.com/DarkGuardianMT/myfunlist/blob/9d8c1d8682da20b17879bdc21602bae524c82002/qa/reviews/tier-list-ui-prototype/mobile-390-light-refined-unranked.png)
- [Full title in Move at 320px](https://github.com/DarkGuardianMT/myfunlist/blob/9d8c1d8682da20b17879bdc21602bae524c82002/qa/reviews/tier-list-ui-prototype/mobile-320-dark-refined-move.png) · [100-item board](https://github.com/DarkGuardianMT/myfunlist/blob/9d8c1d8682da20b17879bdc21602bae524c82002/qa/reviews/tier-list-ui-prototype/desktop-1440-dark-refined-marathon.png)
