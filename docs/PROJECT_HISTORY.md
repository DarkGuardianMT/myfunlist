# MyFunList project history

## CI and deployment reliability review — 3 December 2026

The review adds risk-based, secret-free PR verification and a gated staging release that prepares dependencies, verifies schema and checks both application versions before opening access. MariaDB parity checks use a disposable GitHub Actions service. [Deployment and recovery](DEPLOYMENT.md#automated-staging-deployment)

## Account and Library reliability staging release — 3 December 2026

The owner approved PR #29 at `fdd152efef94cca7d833ccb1a18087697966f9bf` against `359c8037804a5388dd04a6f756219b676d68c796`. Pinned SSH confirmed that checkout and matched the database to the previous verified backup. A temporary maintenance gate blocked private reads, writes and login while allowing the mandatory anonymous health and queryless Open Library probes. The first gate also blocked rewritten health requests. Original access rules were restored before any backup or DDL, and the corrected gate was verified on HTTPS before proceeding.

At 19:23 CET a private native transactional backup passed staging identity, gzip, SHA-256, dump completion and table coverage checks. The dump stayed on the host. An isolated restore into a disposable MariaDB 11.8.9 instance with networking disabled verified all 12 tables, the ledger through 011, the original users schema, and representative account and PNG rows. With the gate active, migration 012 added `users.session_version INT UNSIGNED NOT NULL DEFAULT 1`. Every existing account received version 1. Counts and checksums for original rows matched across accounts and password hashes, media, Library entries, Custom Lists, memberships, Tier Lists, placements, covers, sharing tokens and publication timestamps.

The squash commit `b2c2c2aa3cdcb7af8f83544277484d712cd0ed78` matched the reviewed tree. Mandatory frontend tests, production build, PHP verification, staging upload, HTTPS health and the configured public Open Library validation passed. Process inspection observed new PHP request workers. Parallel independent HTTPS sessions verified the authentication boundary before lifting maintenance. The original access rules were restored after synthetic data cleanup. The first HTTPS check immediately after restoring the rules still saw the gate. A follow-up confirmed normal access. [PR #29](https://github.com/DarkGuardianMT/myfunlist/pull/29) · [Deployment](https://github.com/DarkGuardianMT/myfunlist/actions/runs/47192005978)

Live HTTPS checks covered registration, login, logout, restoration, expiry of a pre-upgrade session, revocation of a second session after password change, cookie and CSRF rotation, rejection of stale writes, and preservation of valid sessions after a rejected password change. A separate account stayed authenticated. The Library and import API rejected account mismatches even with valid CSRF. Tracking, interrupted and duplicate-safe import, and committed removal from two Custom Lists passed with cached synthetic media. The initial import sequence received a 503 after the first batch committed. A paced follow-up confirmed the committed batch and completed the retry without duplicates. The pre-upgrade cover and its public sharing link still served the same PNG. Scoped SQL verified removal of synthetic users, owned rows and catalogue fixtures.

Isolated Chromium loopback checks covered delayed Library loading and retry, account-switch import cancellation, and the eight-second Undo and open-list recovery after committed removal. The live checks used HTTPS API requests. This release used pinned SSH directly and created no temporary workflow to retire.

## Account and Library reliability review — 3 December 2026

The review reproduces cross-account continuation of a legacy import and fixes the account boundary, separates session readiness from Library reads, recovers open Custom Lists after deferred Library removals, and adds session revocation with migration 012. The staging release below remains the verified baseline. [Project context](../PROJECT_CONTEXT.md#account-and-library-reliability)

## Automatic Tier List covers staging release — 3 December 2026

The approved PR #28 head was `ec0109f52c3bb42c93da62f1d748fefb8b41d684` against `131ee6bfe993a85e138b8abaf11c5472425f52f8`. Preflight confirmed the 001–010 migration ledger, PHP zlib, 1 MiB raw HTTPS PUT transport, database packet headroom, private filesystem space and a CSP compatible with blob previews. The first run stopped before backup and DDL when HTTPS did not reflect the write pause. It restored the original access rules. [First preflight](https://github.com/DarkGuardianMT/myfunlist/actions/runs/47134966001)

A native transactional backup stayed on the private staging host. At 16:11 CET its database identity, gzip integrity, SHA-256, completion marker and table coverage passed archive verification. The verification covered the archive itself. With API writes paused, migration 011 added the empty InnoDB cover table. The verifier checked the new ledger, columns, primary and unique indexes, revision and byte-size constraints, and deletion cascade. Exact counts and digests matched before and after the migration for accounts, Library data, boards, placements, sharing tokens and publication timestamps. Original access rules were restored after verification. [Backup and migration](https://github.com/DarkGuardianMT/myfunlist/actions/runs/47135303543)

The squash commit `359c8037804a5388dd04a6f756219b676d68c796` passed the mandatory staging workflow, including 449 frontend tests, the production build, PHP verification, HTTPS health and the public Open Library probe. Pinned SSH independently confirmed the deployed SHA, reviewed tree and ledger through 011. [PR #28](https://github.com/DarkGuardianMT/myfunlist/pull/28) · [Deployment](https://github.com/DarkGuardianMT/myfunlist/actions/runs/47135741613)

Synthetic staging HTTPS fixtures verified an exact 1 MiB PNG upload, sanitized PNG delivery and image headers, refresh and fresh-login persistence, unchanged-ranking reuse, changed-ranking replacement and stale-revision rejection. Private, Unlisted and Public permissions, cross-account and CSRF rejection, link rotation and revocation, and Community and public profile references passed. A paced download probe verified the shared owner and guest allowance with uncached `429` responses and `Retry-After`. API deletion and read-only SQL verified cover and placement cleanup before the synthetic accounts were removed. The temporary workflows were retired. Browser-generated cover and desktop/mobile layout evidence comes from the earlier isolated loopback checks. [HTTPS acceptance and cleanup](https://github.com/DarkGuardianMT/myfunlist/actions/runs/47137057605)

## Automatic Tier List covers review — 3 December 2026

Tier List preview cards display revision-bound covers generated from saved boards. Migration 011 adds bounded InnoDB storage with owner and share-token access. [Cover lifecycle and storage](TIER_LISTS_DESIGN.md#automatic-covers)

## Community publication hotfix staging release — 1 December 2026

PR #27 was approved at `2d9f0126ede71ea21dc9daf0621ecf53d4842641` and squash-merged as `131ee6bfe993a85e138b8abaf11c5472425f52f8`. The mandatory staging workflow passed for that commit, including HTTPS health and the configured Open Library check. The pinned staging check verified the deployed checkout, the migration ledger through 010, and UTC native PDO. [PR #27](https://github.com/DarkGuardianMT/myfunlist/pull/27) · [Staging deployment](https://github.com/DarkGuardianMT/myfunlist/actions/runs/46720774432)

Authenticated staging HTTPS tests used the actual profile and list-sharing endpoints for every publication change. Private and Public profile saves, username and biography changes, legacy display-name updates, and all six directed list visibility transitions passed. Public and Unlisted link replacement revoked old tokens. Community reflected fresh eligibility and counts, while valid sharing links remained accessible after an owner made their profile Private. Ownership, CSRF, username uniqueness, no-store responses and public projections passed. Read-only SQL verified when publication dates were assigned, preserved or reset. Both synthetic accounts and their owned data were removed, and the temporary acceptance workflow was retired. [Staging HTTPS acceptance and cleanup](https://github.com/DarkGuardianMT/myfunlist/actions/runs/46721620810)

## Community publication SQL hotfix review — 1 December 2026

PR #26 deployed to staging at `afde8c6` after migration 010. Profile saves and both list-sharing settings endpoints returned HTTP 500 on MariaDB 11.8.9. The staging diagnostic isolated native error 1267 in `? = 'public'`, which compared `utf8mb4_general_ci` and `utf8mb4_unicode_ci`. The review uses one numeric publication flag derived from validated visibility in each write. Migration 010 and the database collation configuration are unchanged. [Deployment](https://github.com/DarkGuardianMT/myfunlist/actions/runs/46672657660) · [Staging diagnostic](https://github.com/DarkGuardianMT/myfunlist/actions/runs/46675181215)

A disposable MariaDB 11.8.9 instance with `utf8mb4_unicode_ci`, UTC, and native PDO prepares reproduced the original error and all four HTTP 500 responses. With the proposed fix, the same requests returned 200. Guarded schema, auth, list, public-profile, Community, and Tier Lists checks passed on MariaDB 11.8.9 and 10.4.32.

## Community discovery review — 1 December 2026

The review adds guest browsing and search at `/community` for Public Custom Lists, Public Tier Lists and opt-in profiles. Migration 010 tracks publication periods so Newest reflects when content became discoverable. Cards reuse the shared list and public profile routes. [Community contract](DEVELOPMENT.md#community-discovery)

## Public profiles review — 30 November 2026

The review branch builds on PR #24's sharing routes. Migration 009 adds opt-in public profiles, while the Profile page provides an authenticated preview and username availability. The guest view shows paginated Public Custom Lists and Tier Lists using their current sharing links. [Public profiles contract](DEVELOPMENT.md#public-profiles) · [List sharing PR](https://github.com/DarkGuardianMT/myfunlist/pull/24)

## Tier List PNG export staging release — 30 November 2026

PR #23 added client-side PNG export of the current Tier List draft in the active theme, including custom media, Unranked and artwork fallbacks. The squash commit `ad7adcb7acb7c1bcafdc463baf7994bcfffff3d3` passed staging deployment, HTTPS API health and the Open Library probe. The release built on PR #22's risk-based development workflow. [PR #23](https://github.com/DarkGuardianMT/myfunlist/pull/23) · [PR #23 staging deployment](https://github.com/DarkGuardianMT/myfunlist/actions/runs/46321425816) · [PR #22 staging deployment](https://github.com/DarkGuardianMT/myfunlist/actions/runs/46319203773/attempts/2)

## Tier Lists custom media staging release — 29 November 2026

PR #21 was reviewed at `92339e0464aab82570d364e7d50c9eedfe3c422c`. The first backup failed because staging PHP lacked `proc_open`. A native transactional dump over pinned SSH stayed on the private host outside Git and the web root. Gzip, SHA-256, the dump completion marker and table coverage passed. Migration 007 preserved application row counts and existing provider placement identities and positions. Archive verification did not include an isolated restore. [Independent CI](https://github.com/DarkGuardianMT/myfunlist/actions/runs/46311741737) · [Failed backup](https://github.com/DarkGuardianMT/myfunlist/actions/runs/46312772239) · [Verified backup and migration](https://github.com/DarkGuardianMT/myfunlist/actions/runs/46313719985)

The squash commit `015902e3fd7e94017ace5ff3ec710b14f52d4f32` deployed automatically with both Tier Lists gates enabled. The authenticated HTTPS smoke verified the deployed Manual Add bundle, mixed provider/custom Save and fresh-login reload, metadata edits, Move, stale-revision rejection, removal and Library independence. The first smoke used the wrong Library request shape. The corrected run passed and the synthetic account and its records were removed. Both temporary workflows were retired. [PR #21](https://github.com/DarkGuardianMT/myfunlist/pull/21) · [Deployment](https://github.com/DarkGuardianMT/myfunlist/actions/runs/46313808414) · [First smoke](https://github.com/DarkGuardianMT/myfunlist/actions/runs/46314116612) · [Passing smoke and cleanup](https://github.com/DarkGuardianMT/myfunlist/actions/runs/46314213536) · [Workflow retirement](https://github.com/DarkGuardianMT/myfunlist/commit/e612574a96701d1d487d9597106abc82ae93fdda) · [Local QA evidence](../qa/reviews/tier-lists-custom-media/report.md)

## Tier Lists staging activation — 22 November 2026

The activation deployed `3c238dd7d63babbee95357a7529ee31a6ec21cb9` with both gates enabled. A private checksum-verified backup preceded migration 006, which preserved the existing account, Library and List row counts. The staging API smoke verified anonymous protection, authenticated board creation, TMDb preparation, Unranked, Move, Save and reload. Loopback Chromium replay verified desktop and mobile navigation with synthetic sessions. The temporary activation workflow was retired and the standard staging build subsequently enabled the frontend gate. [Activation run](https://github.com/DarkGuardianMT/myfunlist/actions/runs/45072440181) · [Activation record](https://github.com/DarkGuardianMT/myfunlist/blob/b4e7a76644a2ef16b843044312ecdc7c58585a0f/PROJECT_CONTEXT.md) · [Standard staging build](https://github.com/DarkGuardianMT/myfunlist/commit/7d8baf474ea457041bcaa1e1a2aae1fc23e4d328)

## Archived project context

The full context from before the documentation refresh is preserved at the PR #21 squash commit. It includes the Cinematic reviews, Discover and Open Library rollout and provider decisions, UI audit results, data contracts and original evidence links. Treat candidate statuses and instructions in that snapshot as historical. The active baseline is in the current project context. [Immutable context archive](https://github.com/DarkGuardianMT/myfunlist/blob/015902e3fd7e94017ace5ff3ec710b14f52d4f32/PROJECT_CONTEXT.md) · [Current project context](../PROJECT_CONTEXT.md)

## Tier Lists authenticated frontend review — 22 November 2026

The frontend review starts from `fa88d109db5863353684f3e5d316aac1277c61da`, after PR #19. The approved Tier Lists editor uses the existing authenticated API for boards, explicit catalogue preparation, and revision-checked Save. The build excludes the editor while gated off. The historical fixture-driven prototype remains separate. [Integration contract and verification](TIER_LISTS_DESIGN.md#phase-5-authenticated-frontend-integration) · [Successful staging baseline](https://github.com/DarkGuardianMT/myfunlist/actions/runs/45045555309)

## Tier Lists Discover catalogue preparation — 22 November 2026

The Phase 4 review starts from `cd00eb4d29a36b2c84ff16aa4e0ca396a1791d63` after PR #18. The board-scoped preparation endpoint reuses trusted catalogue data or resolves new media with the existing providers. It rechecks ownership and allowed types before a catalogue write and keeps board Save explicit. Open Library remains exact-Edition, trusted-cache-only and subject to the existing pilot access rules. The feature remains disabled. [Preparation contract and rollout](TIER_LISTS_DESIGN.md#phase-4-discover-catalogue-preparation) · [Successful staging baseline](https://github.com/DarkGuardianMT/myfunlist/actions/runs/45037940721)

## Tier Lists backend review candidate — 22 November 2026

The approved prototype moved to a backend-only review branch from `ee32a71524a2d161d45d9847d6ee051074a8403f`. Migration 006 adds owned boards, ranked and Unranked lanes, and independent catalogue membership. The authenticated API supports atomic revision-checked saves and stays disabled until deliberate migration and activation. See the [Tier Lists contract and verification](TIER_LISTS_DESIGN.md#phase-3-backend-review-candidate).

The owner authorized remote deletion of the merged branches for PRs #16 and #17. Both squash commits were verified in main, and the existing staging workflow passed at that baseline. The report and 32 prototype screenshots were verified in the local and immutable GitHub archives before deletion. [Successful staging baseline](https://github.com/DarkGuardianMT/myfunlist/actions/runs/44847588474) · [Retained prototype QA](TIER_LISTS_DESIGN.md#immutable-evidence-archive)

## PR #16 Tier Lists prototype approval — 21 November 2026

The owner approved the prototype for the next development phase after independent code and visual review at `9d8c1d8682da20b17879bdc21602bae524c82002`. The [Tier Lists design](TIER_LISTS_DESIGN.md) records the approved UX, proposed backend architecture, unresolved security and rollout decisions, and historical validation.

Before cleanup, the original sixteen screenshots matched their first review blobs. All 33 files in the [immutable review archive](https://github.com/DarkGuardianMT/myfunlist/tree/9d8c1d8682da20b17879bdc21602bae524c82002/qa/reviews/tier-list-ui-prototype) were checked against the reviewed Git tree and GitHub downloads. The report and all 32 screenshots were archived in the owner’s local report and screenshot folders and read back by SHA-256 and byte size. This cleanup removes those 33 temporary paths from the review branch after verification. The prototype and its tests are retained. The test and visual results in the design document are historical.

## PR #15 final review cleanup — 19 November 2026

The owner confirmed independent code and visual review complete for PR #15 at reviewed HEAD `d36a8cba7ecd59f05050fdf3d07524c45731fb01` and authorized removing only this cycle's temporary report and twelve PNGs from `qa/reviews/staging-qa-refinements/`. The [permanent QA record](OPEN_LIBRARY_LIBRARY_INTEGRATION.md#retained-pr-15-qa) retains the supplied PR #14 live staging findings, navigation/recovery contracts, exact-Edition and account/cache/cooldown safeguards, latest validation counts, actual Light/Dark desktop/mobile findings, failure history, warnings, known UI limits and deployment/production gaps.

Before removal, all thirteen files in the [immutable report](https://github.com/DarkGuardianMT/myfunlist/blob/d36a8cba7ecd59f05050fdf3d07524c45731fb01/qa/reviews/staging-qa-refinements/report.md) and [twelve-image archive](https://github.com/DarkGuardianMT/myfunlist/tree/d36a8cba7ecd59f05050fdf3d07524c45731fb01/qa/reviews/staging-qa-refinements) were fetched at the exact reviewed commit and matched against local Git blob hashes. Separate local copies were retained in the owner's approved report/screenshot archive folders and verified by SHA-256 and byte size, without conflicting overwrites or duplicate copies. Private machine paths are omitted from permanent documentation. Unrelated historical evidence remains unchanged.

This is documentation/evidence-only cleanup: the recorded **101 focused unit passes, 409 full-suite passes, 12 existing platform skips, 18 focused headless passes, 104 full headless passes, production build and 97 pre-cleanup documentation-link passes** are earlier implementation/review results, not new execution. Cleanup checks cover Markdown file/heading links, immutable archive accessibility, stale evidence references, exact changed-file scope, unchanged application/tests and whitespace. No application, build, browser, PHP or database suite is rerun. Independent review completion does not establish deployed behavior or production readiness; merge, deployment and branch deletion remain separately unauthorized.

Executed cleanup checks passed: **91 local Markdown file/heading links** across the four updated permanent documents and README; **14 distinct immutable archive links** (report, twelve images and directory), with all thirteen file contents accessible at the reviewed ref and Git blob hashes matched; **13 local archive files** reverified by SHA-256/size; **288 tracked text files** scanned for stale evidence references. Exact diff scope is **four modified permanent documents plus thirteen deleted temporary files**; application, tests, dependencies, backend, configuration, workflows and unrelated evidence remain unchanged. `git diff --check` passed. These new documentation/archive checks are separate from the historical 97-link and application results above.

## PR #15 independent-review follow-up — 19 November 2026

The existing repository and `origin` (`DarkGuardianMT/myfunlist`) were verified before the follow-up. The clean `review/staging-qa-refinements` branch and fetched PR #15 head both matched reviewed commit `04539f5`. No clone, worktree, branch or PR was created; unrelated repositories were unchanged.

Independent review found that Add to Library stayed enabled after `edition_unavailable`, allowing repeated rejected saves alongside Search again. The existing component-local rejection flag now disables Add and blocks the save handler before it can clear feedback or issue another request. Search again uses the existing primary theme colors and weight. A successful renewal provides a fresh eligible save component; a failed/rate-limited renewal has no old save action, and blocked recovery leaves the rejected action disabled. Another explicit save is always required. Other errors, unrelated cards, exact identity, server verification, authentication/membership, cooldown/deduplication and late-account-response guards retain their behavior.

Follow-up validation passed: **101 focused unit tests**; full `npm test` **421 total, 409 passed and 12 existing Windows Linux/POSIX skips**, zero failures; production build (120 modules); focused headless **18/18** in 39.7s; full isolated headless **104/104** in 5.0 minutes with clean teardown and exit 0; **97** local documentation file/heading links and `git diff --check`. The same Node 24.22.1/Playwright 1.64.1 managed headless setup and synthetic network isolation were used. No new test failure or platform skip was introduced; existing negative-fixture, timer, color/native-stderr and LF/CRLF warnings remain. No standalone PHP/database suite was rerun for this single-component frontend change.

Regression coverage explicitly attempted emitted save events as well as disabled-button clicks, checked unrelated-card and other-error behavior, rejected late account feedback, and verified failed/cooldown/same/changed/missing renewal without automatic writes. Responsive recovery checks covered 320px, 390px and 768px, with 44px primary actions and a visible 2px keyboard focus outline. Eight recovery screenshots were regenerated and opened in both themes on desktop/mobile; four earlier Home/eligibility images were retained unchanged. The [retained QA record](OPEN_LIBRARY_LIBRARY_INTEGRATION.md#retained-pr-15-qa) and immutable archive preserve those findings after the authorized cleanup above. Deployed real-provider/trust-expiry, account persistence, physical-device and screen-reader acceptance remain separate release checks. No backend/schema, configuration, dependency, feature-flag, workflow, hosting, merge, deployment or branch deletion accompanied the follow-up.

## Staging QA refinements — 19 November 2026

`review/staging-qa-refinements` starts from freshly fetched main `9f58e47` (merged PR #14), with a clean baseline. The owner's completed live staging QA confirmed deployment, all five search flows, exact-Edition quick-add and authenticated Library/Lists, with no critical/high defects. It found medium QA-01: an unsent Discover draft survived Detail Back correctly but then overrode a new matching Home submission. Two related UX opportunities concerned stale trusted-Edition recovery and unclear eligibility feedback. These are supplied live findings, not new deployed checks by this task.

Explicit Home submissions now mark only their resolved navigation in session memory. Both Discover loaders initialize input from the new submission, reuse matching results and update only the active snapshot, while contextual Detail/Back/Forward restoration remains. Open Library's unverifiable-Edition feedback adds Search again for the submitted query/options, bypasses the matching client cache, preserves unrelated caches/cooldowns/deduplication and never retries saving. Returned changed/missing Editions require a new explicit eligible save action. Reliable identity/title/language rejection reasons appear on closed cards; generic server trust rejection stays generic because the existing API does not distinguish expiry, absence and conflicts. README now describes provider order instead of obsolete sorting/title-reranking claims. See [navigation](DISCOVER_PROVIDER_STATE.md#explicit-submissions-and-staging-qa-01) and [recovery](OPEN_LIBRARY_LIBRARY_INTEGRATION.md#staging-qa-recovery-refinements).

Final focused unit checks pass **97/97**. Full `npm test` passes **405**, with **12 existing Linux/POSIX skips on Windows** (417 total), zero failures. Production build passes with 120 modules. Full isolated `npm run test:ui -- --global-timeout=600000` passes **104/104** desktop/mobile tests in 4.9 minutes with clean teardown, including all 18 new refinement cases. The corrected earlier focused run passed 14/14 before cooldown/navigation cases were added. Documentation file/heading links, scoped diff review and `git diff --check` pass. Backend, schema, dependencies, configuration, workflows and historical evidence are unchanged; no standalone PHP provider/API suite, database-writing test or live provider/account access was performed for these frontend changes. No merge, deployment or branch deletion accompanies this review.

Ten sanitized screenshots (700,245 bytes) from the final full run were opened and inspected, then exported for review without overwriting history. The follow-up subsequently refreshed recovery frames and added two Light captures; the [permanent QA record](OPEN_LIBRARY_LIBRARY_INTEGRATION.md#retained-pr-15-qa) identifies the final twelve-image archive. Desktop Light showed matching Inception input/results and aligned cards; Light/Dark Open Library frames showed compact recovery and a renewed enabled save with stale feedback removed. Mobile 390px frames showed the fixed input, readable wrapped recovery feedback and 44px Search again above fixed navigation; the renewed frame retained the exact-Edition caveat and optional Details. Both 320px theme frames showed a specific missing-title explanation without an unavailable save action. Responsive assertions found no page/control overflow at 320, 390 and 768px. The existing long native desktop language-matching option remained truncated. Mobile Home captures showed the input/search panel with cards below the viewport; narrow eligibility captures focused the first card. These intentional capture limits did not establish complete physical-device acceptance.

Initial focused unit failures exposed invalid fixtures (a game missing its required platform list and a missing Edition incorrectly returned under strict matching); fixtures were corrected without relaxing validation. Existing empty-result manual-search assertions were updated to require a renewal request; ordinary cached-empty/navigation coverage remains. The first 14-case headless run passed six and failed eight because second Home submissions did not reselect their category after Home remounted. Correcting that fixture produced 14/14 and the final full 104/104. No unresolved final assertion/teardown failure remains. Expected negative-provider, Vue route/Vite WebSocket, experimental timer, PowerShell color/native-stderr and Git LF/CRLF warnings were observed; raw logs/traces/profiles were excluded. Node 24.22.1 and Playwright 1.64.1 used managed headless Chromium 156.0.8078.4 (revision 1248), synthetic fixtures and blocked unexpected external traffic; unexpected browser/network counters were zero.

Release gaps remain: no new staging deployment or independent deployed-browser retest of QA-01/renewal, no live-provider/trust-expiry or real auth/persistence retest, and no physical-device/screen-reader acceptance. Browser renewal cannot bypass server cooldowns, refresh a still-valid shared server snapshot or guarantee that conflicting metadata becomes eligible. Generic 409 feedback cannot identify the precise server cause without an API change. Remove only this cycle's temporary QA evidence before an approved merge unless permanent retention is separately approved. Merging into main triggers staging deployment and requires separate approval; branch deletion remains separately unauthorized.

## Discover and quick-add final QA cleanup — 18 November 2026

For PR #14, the owner authorized removal of only the temporary `open-library-quick-add` and `discover-provider-state` review directories: two reports and ten screenshots. Meaningful test results, actual visual findings, intermediate failures, warnings and cache-only/release limitations are retained in the [quick-add QA record](OPEN_LIBRARY_LIBRARY_INTEGRATION.md#retained-quick-add-qa) and [Discover verification record](DISCOVER_PROVIDER_STATE.md#verification), with immutable links to the original evidence. Context and review-description links now use permanent documentation. The cleanup is documentation/evidence-only; application code, tests, backend, schema, hosting and unrelated historical evidence are unchanged. Focused Markdown-link, scope and whitespace checks verify the cleanup. PR #14 stays ready for review and PR #13 stays open; no merge, deployment or branch deletion is authorized.

## Discover provider and return-state candidate — 18 November 2026

`review/discover-provider-state` starts from main `44de0ea`, carrying the separately implemented PR #13 quick-add commit because it was not yet merged. The candidate makes Open Library the Books default only when its frontend gate is enabled, preserves explicit provider URLs and forbids automatic fallback. It shares bounded display snapshots across all search flows, restores them beyond API TTL, and handles clearing without erasing the current cards or repopulating future returns from stale responses. Only the active browser query's snapshot/cache entry is invalidated; server cache/admission and existing API cache/cooldown policies remain. See [design and verification](DISCOVER_PROVIDER_STATE.md). No backend/database/hosting operation, merge, deployment or branch deletion accompanies this review.

## Open Library quick-add candidate — 17 November 2026

From merged PR #12 at `44de0ea`, `review/open-library-quick-add` moves the existing selected-Edition save control onto the closed Work card, beside its language tags. Edition Details stays optional and has no duplicate save control; invalid/missing selections explain why saving is unavailable. Existing authentication, membership, loading, duplicate prevention and error/cooldown behavior are reused without changing backend, schema or provider limits. See the [quick-add review](OPEN_LIBRARY_LIBRARY_INTEGRATION.md#quick-add-review-candidate) and [retained QA findings](OPEN_LIBRARY_LIBRARY_INTEGRATION.md#retained-quick-add-qa). No merge or deployment is authorized.

## Open Library Library final QA cleanup — 17 November 2026

The owner authorized PR #12 final merge preparation on `review/open-library-library-integration`. Both temporary QA reports and ten screenshots were removed only after preserving unit/headless/PHP results, the 28-assertion real MariaDB follow-up, desktop/mobile inspection findings, historical failures/warnings and cache-only/release limitations in the [integration verification record](OPEN_LIBRARY_LIBRARY_INTEGRATION.md#verification-and-limitations). References now point to that retained record or immutable historical evidence. Application code, tests, schema, budgets and hosting settings are unchanged; unrelated historical evidence is preserved. Documentation/scope checks precede push and marking the PR ready for review. Merge, deployment and branch deletion remain separately unauthorized.

## Open Library persistence verification follow-up — 17 November 2026

PR #12's [retained persistence follow-up](OPEN_LIBRARY_LIBRARY_INTEGRATION.md#real-mariadb-persistence-follow-up) reproduced the unavailable test target as MariaDB error 1049: `myfunlist_test` did not exist. With explicit testing/exact-name/loopback guards, only the verified-new disposable schema was created and existing migrations 001–005 applied. The requested persistence suite passed all 28 assertions on XAMPP MariaDB 10.4.32: saved metadata across a fresh connection, duplicate adds, account ownership, statuses/ratings, separate Google identity and Custom List membership/cascades. Synthetic records were removed by the suite and verified absent afterward. No application fix, existing database reset, server configuration change, merge or deployment occurred. This follow-up resolved the local persistence verification gap without claiming Oracle MySQL, real shared-budget concurrency or deployed acceptance. Its results and the original visual findings are retained in the integration document after the subsequently authorized temporary-evidence cleanup.

## Open Library Library integration candidate — 17 November 2026

The `review/open-library-library-integration` candidate starts from main `e6643de` (merged PR #11). Exact selected Edition identities now use the existing authenticated Library/List tracking and detail navigation. Unseen Editions resolve exclusively from fresh trusted shared search-cache metadata under existing client admission, with separate Work provenance, fail-closed conflict/expiry handling and no new provider HTTP. Persisted public details explain their saved-search fallback. No schema migration, provider-default, access-flag, rate-limit, hosting or deployment change is included. See the [design and retained QA findings](OPEN_LIBRARY_LIBRARY_INTEGRATION.md). The initial guarded persistence suite could not connect to the isolated test database and stopped before writes; the subsequent follow-up above resolved that local verification gap. This candidate has not been merged or deployed.

## Open Library public access preparation — 16 November 2026

The `review/open-library-public-access` candidate from main `66f1fc7` introduces default-disabled private public discovery while preserving tester-only fallback, main-pilot 404 precedence and all existing provider/database safeguards. Google Books remains default; Open Library wording is public-facing and read-only. Deployment verification now requires one explicit access mode and exact queryless response (disabled 404, tester-only 401, public 422), with pre-SSH configuration validation. The [rollout guide](OPEN_LIBRARY_PUBLIC_ACCESS.md) records private registration/contact/Hostinger/shared-database/client-IP gates, ordered activation and emergency rollback. No live provider requests, database changes, private settings, merge or deployment accompany this work. Local results and temporary screenshot evidence are recorded in the review report; public availability remains unverified.

## Discover navigation fix candidate — 7 November 2026

Following the owner-reported staging issues, `review/discover-navigation-fixes` restores bounded TMDB/RAWG/Google browsing snapshots without remount/expiry retries, retains pending-request deduplication and explicit refresh, adds validated internal Discover/Library/List return navigation and switches bare Discover/Home to Movies with explicit/legacy-compatible Books URLs. One bounded staging game search returned 503 `provider_unavailable` in 8.2 seconds; the generic mapping prevents a definitive key/upstream/transport diagnosis. See [behavior and diagnostic limits](DISCOVER_NAVIGATION_FIX.md). Backend runtime, provider configuration/limits, database and hosting settings remain unchanged. Delivery uses one review PR. The owner reviewed the temporary QA evidence and subsequently approved its task-specific cleanup and squash merge to staging. Verify the automatic workflow result independently. Branch deletion and public production release are not authorized.

## Cinematic UX refinement candidate — 7 November 2026

Following the PR #8 release, `review/cinematic-ux-refinements` refines uncropped game artwork, shared media ordering, local Discover result filters, compact editable Library tracking/menu controls and a keyboard-operated Library category bar. No backend/provider contracts change. Unit checks pass 345 tests with 12 existing platform skips; build and 58 isolated headless tests pass. See the [implementation, limitations and retained QA summary](CINEMATIC_UX_REFINEMENTS.md). The owner reviewed the temporary screenshots and approved their task-specific removal and the squash merge to staging. Production release and deletion of the review branch are not authorized; actual staging deployment success must be verified separately.

## Complete Cinematic frontend candidate — 7 November 2026

The owner requested the remaining redesign in one branch/PR. `review/cinematic-complete-redesign` rebuilds Library around substantial artwork and Comfortable/Compact/List modes, recomposes all four Discover types and read-only Open Library, and completes Detail, private Lists and account forms with shared artwork and collection components. Home/mobile navigation are refined without changing provider, account, persistence or API contracts. Node verification passes 343 tests with 12 existing platform skips; build and all 48 isolated headless tests pass. An additional two-test responsive run explicitly verifies actual dark/light themes at 320/768px. See the [complete adaptation](CINEMATIC_COMPLETE.md) and [retained QA findings](CINEMATIC_COMPLETE.md#retained-complete-cinematic-qa). The owner subsequently approved removing only this task's temporary report and 39 screenshots, squash merging PR #8 and its existing automatic staging deployment. Historical Phase 1 records remain intact. Workflow and HTTP verification determine release success; the review branch must not be deleted.

## Cinematic redesign review, Phase 1 — 7 November 2026

The owner selected Cinematic concept A from the complete design exploration archive. The `review/cinematic-redesign-phase1` candidate implements its dark/light foundation, desktop top/mobile navigation, real-search Home with an account Library shelf, and artwork-first Books/Movies/TV/Games discovery. Google remains default; Open Library remains manually selected, read-only and tester-only. Library/Lists/Detail compositions, APIs and schemas remain unchanged. Final Node 24.15 checks passed: 342 unit tests with 12 existing platform skips, production build and 32 isolated mocked headless UI tests. The [archive comparison](CINEMATIC_PHASE1.md) and [retained Cinematic QA](CINEMATIC_PHASE1.md#retained-cinematic-qa) record differences, inspection and limitations. The owner subsequently approved final cleanup, squash merge of PR #7 and automatic staging deployment. Only this task's temporary report and 23 screenshots are removed for merge preparation; earlier historical evidence and design documents remain preserved. The review branch must not be deleted.

## Discover Books visual redesign, Phase 1 — 6 November 2026

The `review/ui-redesign-phase1` candidate adds the paper/ink design foundation, an editorial Discover Books layout and compact artwork-led Google/Open Library cards. Detailed Work/Edition metadata moves into keyboard-accessible disclosures; Google remains the default and Open Library remains read-only and tester-only. Unit/build and mocked headless checks pass. See the [design direction](UI_DESIGN_SYSTEM.md) and [retained visual QA findings](UI_DESIGN_SYSTEM.md#retained-phase-1-qa). The owner subsequently approved the design, merge and staging deployment. Final merge preparation removes only this task's temporary report and eighteen screenshots, retaining its findings in the design documentation and preserving historical evidence. No backend or activation setting is changed.

## Open Library tester-only staging release — 5 November 2026

PR #4 was squash merged as `96139a1eb1f4a9bd666419f9ddd870770312f155`, and [Deploy staging](https://github.com/DarkGuardianMT/myfunlist/actions/runs/42116549760) succeeded. Independent read-only HTTPS checks confirmed health 200, anonymous pilot 401 and the enabled manual Open Library selector with Google as default. The owner supplied the authenticated real-search and private configuration confirmation. Review branches were retained; no extra provider search or private configuration change accompanied release verification.

## Open Library tester access - 5 November 2026

The separate `review/open-library-tester-access` candidate restricts the enabled pilot API to existing sessions and a private, bounded account-ID allowlist. Disabled behavior, other routes and MySQL/provider protections remain unchanged. Provider/API suites, affected PHP syntax and nine focused frontend regressions pass. Activation PR #4 remains separate and must reconcile its anonymous probe with tester-only authentication before activation; no settings, flags, merge or deployment changed. See [tester configuration](DEPLOYMENT.md#configuration).

Historical milestones and verification records moved out of the current-state reference during the 2026-10-28 documentation refresh. Use [PROJECT_CONTEXT.md](../PROJECT_CONTEXT.md) for present behavior and [AGENTS.md](../AGENTS.md) for mandatory working rules. Original UI/Work reports, screenshots, measurements and recovery archives must remain unchanged outside this summary.

The [pre-refresh context at 8d1aa53](https://github.com/DarkGuardianMT/myfunlist/blob/8d1aa53cc6cc9add893c6f834a75f484bcd70479/PROJECT_CONTEXT.md) retains the full earlier implementation narrative in Git. It is a historical snapshot: its pending Batch 1–3 browser-QA statements and publication/deployment status are superseded below.

## Foundations and account persistence

Trackora was the earlier vanilla-JavaScript prototype; MyFunList became the main Vue project. The frontend grew from browser-local tracking to four media types and then account-backed persistence.

September 2026 work introduced the PHP API, CLI migrations/core schema, native session authentication, authoritative Library resolution and legacy import. Private Profile/password management and mixed-media Custom Lists followed. Later fixes stabilized account transitions and list consistency. Implementation contracts now live in the current context and development guide rather than being duplicated here.

## Local database recovery record — September 29

The earlier local audit found evidence of an XAMPP data-directory replacement and logical restore. The original cause was unconfirmed. Read-only checks found the restored development schema/data consistent with fresh migrations; both development and isolated test databases passed checks after a clean MariaDB restart with recovery disabled. The recorded run also passed backend tests and live TMDB/RAWG searches.

A fresh logical backup and verified stopped-data-directory copy were recorded outside Git under XAMPP's recovery directory. Preserve old data directories/recovery exports. This historical record does not establish their current availability or authorize restoration, deletion or a new destructive test run.

## Release and portfolio reviews — September/October

Durable API rate limits, guarded isolated-database tests, Light/Dark themes, backend TMDB/RAWG discovery and mobile bottom navigation were implemented before the deployment milestone.

The October 9 portfolio review scanned 34 existing commits and 384 local file blobs, including unreachable objects, and reported no genuine committed credentials or database exports. The owner accepted the author's personal email in commit metadata. Ignore rules were expanded for sensitive local artifacts; compatible dependency security fixes and setup/development/deployment guides were added. No open-source license was selected.

That review passed 51 frontend tests at the time, production build, PHP/JavaScript syntax, non-database safety/discovery checks, Composer validation/platform checks and advisory checks. Local startup, same-origin proxy and anonymous/CSRF/API-error smoke checks passed; backend credentials were absent from built assets. The local database port refused connections during that run, so its health check failed and database-resetting tests were not run. This is separate from the earlier recovery verification.

Repository visibility was private at that historical review; the record is not a current visibility or publication gate. Likewise, an old credential/dependency scan is not a continuing security guarantee.

## Staging and Media Detail — October 27

The staging workflow was introduced in `455322a` and completed in `2322dd5`, targeting the Hostinger staging host. The deployment runbook remains the authoritative operational procedure.

| Commit | Media Detail milestone |
| --- | --- |
| `53cd948` | Normalized provider-side detail resolution, including book date/ISBN precision and bounded public metadata |
| `48ceac1` | Public detail API, strict source IDs, independent rate limit and deterministic API/provider tests |
| `152ee42` | Vue detail pages, errors/retry and public metadata cache; local fixture browser checks included refresh, themes and layouts down to 320px |
| `1cdb3e7` | Shared card artwork/title navigation and browser-history scroll restoration |
| `4a18c42` | Detail Library actions, shared controls and list-cache invalidation on Library removal |
| `2350260` | Lazy private Add to List without prefetching list contents, with account/context guards |

Two live server-authenticated RAWG responses were recorded during detail development to confirm field shapes. This historical provider check is not general live-browser QA.

## Completed UI audit batches

| Batch / commit | Delivered scope | Completion record |
| --- | --- | --- |
| 1 / `eaeb34d` | A1/A2: Discover query/type/cache/return context, Library filter persistence and render-aware scroll restoration | Automated tests and live Work browser QA passed |
| 2 / `9dce96d` | B1/B2/B3/B7: compact responsive Media Detail; actions before synopsis; authors near title; concise classifications with full disclosure; improved action targets | Media Detail automated tests and live Work browser QA passed |
| 3 / `aa377a9` | A3/D2: bounded Discover BookCard metadata/full-info access, bottom action alignment and balanced 2×2 mobile type switcher | Automated tests and live Work browser QA passed across requested viewports and both themes |

The project owner supplied these completed Work QA statuses for this documentation refresh. Original reports/screenshots are not tracked in this repository and were not independently re-run here. Earlier implementation-time limitations in local computer/browser access are superseded by that later Batch 1–3 confirmation, not by invented new checks.

B3-L1 remains open: Work QA measured Library-page status/rating targets around 40px and Remove around 38.4px rather than the intended 44px. This low-severity residual does not invalidate the completed Media Detail changes. Batch 4, Batch 5/B6 and other remaining work are listed in the current roadmap.

## Discover Search V1 — October 28

Commit `8d1aa53cc6cc9add893c6f834a75f484bcd70479` implemented bounded Google Books candidate ranking, field/language/sort constraints and filter-aware URLs/cache. Its implementation run passed all 184 frontend tests, production build, JavaScript/Vue syntax, scoped CSS checks and non-destructive PHP provider/API suites. Database-resetting tests were not run.

[Staging workflow 40751645647](https://github.com/DarkGuardianMT/myfunlist/actions/runs/40751645647) completed successfully, including API health. A separate HTTPS check confirmed the deployed Discover bundle contained the filter controls and 40-result request setting; health returned `data.status=ok`.

Search V1 live-browser QA is not yet confirmed. The implementation run had no browser connector and native Chrome app access timed out awaiting approval. The later Work confirmation above covers UI audit Batches 1–3, not Search V1. Full public-launch security/operations verification also remains separate.

## UI audit Batch 4 — October 29

Implementation started from HEAD `758c720`. The original October 27 `MYFUNLIST_UI_AUDIT.md` and the Batch 2 `MYFUNLIST_BATCH2_VISUAL_QA.md` were read from the owner's local workspace. Original reports, screenshots and measurements were preserved.

| Finding verified against the original evidence | Implemented fix |
| --- | --- |
| A4: Successful addition produces misleading no-match feedback | Match the full Library before excluding existing members. Show “All matching Library items are already in this list” after the last eligible match is added; reserve “No Library items match” for absent matches. Preserve the filter and make removed members eligible again |
| B4: Create/add forms dominate existing-list browsing | Initially collapse Create a list and Add from Library using native disclosures. Compact create/edit forms, retain labels/validation/error feedback, distinguish primary and Cancel actions, reset cancelled edits, and return focus after closing forms |
| B5: Custom List organization requires leaving Library | Reuse the lazy Media Detail picker directly on each Library card with unique labels/control IDs; keep the route, personal state and browsing preferences intact |
| D3: List picker still offers an already-completed add | Remember memberships confirmed by reads/add responses within the account session; label/disable satisfied choices and guard repeat submissions on Library and Media Detail. List removals restore eligibility; account/Library removal clears private knowledge |
| B3-L1: Library-card targets remain below 44px | Set status/rating selectors and Remove controls to minimum 44×44 CSS pixels; retain native controls, accessible names and focus treatment |

Nine new targeted tests in `tests/libraryListsUx.test.js` cover filtered-add/removal/re-add behavior, create/edit disclosures and validation, empty/filter/loading/error distinctions, all four card pickers, summary-request deduplication, duplicate/error feedback, membership invalidation/account separation, cancelled queued requests and computed CSS minimums/keyboard focus. Existing list-view tests now open the disclosures; Media Detail regressions assert that repeated successful/duplicate adds remain disabled. An existing Library test now targets Remove by class instead of assuming it is the only button.

Automated verification: `npm test` passed all **200 tests**; `npm run build` passed. No backend code/contracts or provider-search logic changed. Tests used fetch doubles and did not connect to or modify any database. No PHP/database integration tests were run.

Local preview and independent live-browser QA were **not completed**. The browser access host was unavailable; native Chrome access was stopped because the computer-use tool could not determine the browser URL confidently enough to enforce policy. The requested **320×740, 390×844, 768×1024 and 1440×900, Light/Dark** matrix remains unverified. Computed CSS minimums in jsdom are not rendered browser measurements. Cross-tab/device membership changes require refresh; unknown membership still uses the idempotent API. Batch 5 Undo and remaining D1 rating polish are deferred.

Staging workflow and API-health results are reported separately in the task delivery; local validation alone does not establish deployment success or public-launch readiness.

## Batch 4 D3 persisted membership follow-up — October 30

Baseline: `a25d10740dd18537e904070a0e57ff6e7eea6b1e`. Read the original `MYFUNLIST_BATCH4_LIVE_QA.md` inside the owner's `MYFUNLIST_BATCH4_LIVE_QA_EVIDENCE.zip` without extracting over or altering the evidence. That report held Batch 4 acceptance: 32/32 freshly loaded Library pickers offered already-satisfied membership, with the same offered-choice defect on TV Detail. B4 and the 120 B3-L1 target measurements passed; A4/B5 retained the report's coverage limitations.

Source investigation confirmed that picker initialization fetched only summaries. The in-memory membership map was populated by list-detail reads and local add responses, and unknown entries were interpreted as absent. The existing account-scoped, idempotent PHP Add endpoint preserved unique records but could not correct initial picker eligibility without an unnecessary POST.

Added authenticated, read-only `GET /api/v1/lists/memberships`: one ownership-scoped query per page, at most 500 ID pairs, numeric keyset pagination, no media metadata and no schema changes. Shared lazy hydration publishes only a complete snapshot. Library/Media Detail pickers wait for success, label/disable satisfied choices, retain eligible alternatives, and offer explicit retry after failure. Account generations, mutation revisions and shared per-pair Add promises protect stale state and duplicate requests. Remaining open pickers recover after Library removal resets private caches. Existing identities, status/rating fields and mutation contracts are unchanged.

Automated verification: all **227 frontend tests** and production build passed; changed PHP files passed syntax checks; Composer strict validation, database-safety checks, non-destructive provider/API suites passed. The new membership API suite has **22 assertions** using the real bootstrap/session route pipeline and a storage double that rejects all writes and unrelated reads. No database-writing suite, migration or live provider request was run. Regressions cover persisted membership on all four Library types and Media Detail, loading/failure/retry, eligible alternatives, removal/reset/re-add, pagination, concurrent consumers, account transitions, stale mutations and duplicate POST suppression.

No new local preview or independent live-browser QA was performed for this fix. Rerun the report's refresh/picker matrix and its uncovered error/retry/request checks before accepting Batch 4. Other browser tabs/devices still require refresh; pagination is not a cross-request database snapshot under external concurrent writes. Deployment verification is reported separately in the delivery.

## UI audit Batch 5 / B6 — October 30

Started from `73066317f0ae465c76192dbf94e5539114e6d279` and reviewed the original B6 finding in the owner's read-only `MYFUNLIST_UI_AUDIT.md`. The finding described immediate Library removal with no visible recovery, including a rated item; it did not establish whether manual re-add restored tracking data. Original reports, screenshots and evidence archives were preserved.

Library and Media Detail now share an eight-second deferred-removal queue in `useLibrary`. Canonical Library records remain intact; a display projection hides pending cards. Undo cancels the timer without API writes, retaining original Library/provider IDs, status/rating, Custom List memberships and filter/sort position. Independent jobs, exact-entry/account guards and checks after CSRF protect duplicate clicks and account changes. At expiry, the existing DELETE starts; only confirmed success updates canonical state and invalidates Lists. Failures reveal the same local record with an uncertain-outcome announcement and no reconstruction or automatic retry.

The app-level title-specific notices persist across SPA navigation, use native 44px Undo/Dismiss buttons, persistent live regions and focus recovery, and fit above mobile navigation using existing theme tokens. Unsent intentions are cancelled on account reset, forced Library reload, root unmount and pagehide; no deletion intent is persisted or replayed. Already-dispatched requests may still complete after refresh, closure or logout. Exact timing, interruption semantics, limitations and the remaining viewport/theme acceptance checklist are in [Library removal Undo](LIBRARY_REMOVE_UNDO.md).

Automated validation passed: **256 frontend tests**, including **29 new Undo regressions**, and production build. Existing removal regressions now explicitly advance the deferred deadline. Tests use clocks/fetch doubles without live database/provider/account writes. Backend code and schema were unchanged; no PHP/database-writing suite or migration was run. No new local preview or independent live-browser, physical-device or screen-reader QA was performed. Deployment workflow/HTTP results are reported separately in delivery; D1 rating presentation remains outside this task.

## Book Search V2 Phase 2B - 1 November 2026

Owner selected Open Library as intended primary discovery, with a separate Google Books secondary view. The Work/search-selected Edition frontend was implemented read-only behind a disabled build gate; no edition catalogue or saving was added. Google now retains returned order/all candidates with powered attribution and book links. Shared admission retains budgets with a bounded 150ms lock wait and explicit busy/manual-backoff responses. The pre-existing Phase 2A proposal and original evidence remain preserved. See the [implementation and activation report](BOOK_SEARCH_V2_PHASE2B_IMPLEMENTATION.md) for actual scope and outstanding Hostinger/policy gates. No live activation, push, deployment, registration, database startup/write or independent browser QA accompanied this implementation.

## Open Library MySQL budget ? 4 November 2026

Replaced the disabled pilot?s file/flock state with a bounded InnoDB singleton, short admission/completion transactions and durable non-expiring reservations. Existing API, Work/Edition adapter and frontend remain unchanged. Local isolated MariaDB tests exercised independent workers, migration compatibility, spacing, client/cache limits and crash/rollback behavior; the full backend suite, frontend tests and build passed. No Hostinger change, live provider request, real migration, activation, merge or deployment was performed. Original readiness/diagnostic evidence is preserved. See [decision and validation](OPEN_LIBRARY_MYSQL_BUDGET.md) for the deliberate crash-recovery availability tradeoff and remaining gates.

## Open Library frontend QA - 5 November 2026

Reviewed the existing read-only Vue discovery from `e640958` with synthetic provider/session/cover data only. Fixed component-remount cooldown loss by retaining the deadline in the Open Library service, without activation or deployment changes. Added focused cache/cooldown regressions and isolated headless enabled-component fixtures; ordinary application smoke tests retain the disabled build flag and zero pilot requests. Final Node 24.15.0 checks: 337 frontend tests passed, 12 existing platform skips, production build passed and all 14 desktop/mobile headless checks passed. Eight sanitized screenshots were visually inspected and shared temporarily on the review branch. See the [frontend activation review](OPEN_LIBRARY_FRONTEND_ACTIVATION.md) for exact flags, workflow checks and remaining owner/policy/operational acceptance gates. The owner supplied later Hostinger CLI/HTTP smoke success and migration 005 status; no live host/provider/database verification was repeated. Activation remains No-Go until separately reviewed and approved.
