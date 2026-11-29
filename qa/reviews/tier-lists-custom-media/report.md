# Tier Lists custom media QA

Review branch `review/tier-lists-custom-media`, based on `7d8baf474ea457041bcaa1e1a2aae1fc23e4d328`. The review covers Manual Add, metadata editing and removal, ordered placement alongside provider items, and private persistence through the existing board Save.

## Automated checks

| Command | Result |
| --- | --- |
| `npm test` | 436 passed, 13 existing Windows skips, 0 failed. |
| `npm run build` with the default gate and with `VITE_TIER_LISTS_ENABLED=true` | Both passed on Node.js 24.15.0. |
| `npm run test:ui -- tests/ui/tierListsIntegration.spec.js --global-timeout=600000` with `MYFUNLIST_UI_TEST_TIER_LISTS=true` | 21 passed, 7 intentional viewport, drag and feature-gate skips, 0 failed. |
| `npm run test:ui -- --global-timeout=600000` with the default gate | 121 passed, 35 intentional skips, 0 failed. |
| `composer --working-dir=backend test` | Passed on PHP 8.2.12 and disposable MariaDB 10.4.32, including 85 custom-media API assertions and 13 custom-media database assertions. Existing provider, preparation, API, Library and Custom Lists suites passed. |
| PHP syntax checks and `composer --working-dir=backend validate --strict` | All nine changed PHP files passed lint, and Composer configuration passed strict validation. |

The guarded database suite used a fresh, loopback-only MariaDB instance with explicit `APP_ENV=testing` and `DB_DATABASE=myfunlist_test`. The schema test applied 001–006, seeded an existing board, provider placement and Library entry, then applied 007 and verified that the data and board revision survived. A second migration run skipped all applied versions.

The headless review used Windows, Node.js 24.15.0, Playwright 1.64.1 and Chromium Headless Shell 156.0.8078.4. A dedicated loopback Vite server and per-test browser contexts used synthetic sessions, boards, provider results and artwork. The Open Library build gate stayed off. Existing Open Library component tests use a separate synthetic harness. The fixture accepted the expected mock HTTP responses and reported no unexpected requests, HTTP errors, failed requests, console errors or page errors in the passing Tier Lists run. Browser assertions covered invalid fields, no-referrer artwork, an unavailable cover fallback, keyboard tab navigation, Move, desktop drag-and-drop, Save and reload, metadata editing, removal, dirty-draft warnings and revision-conflict recovery.

## Inspected screenshots

| Viewport | Manual Add | Saved board |
| --- | --- | --- |
| 1440 × 900 | [Light](desktop-1440-light-manual-add.png) · [Dark](desktop-1440-dark-manual-add.png) | [Light](desktop-1440-light-mixed-board.png) · [Dark](desktop-1440-dark-mixed-board.png) |
| 390 × 844 | [Light](mobile-390-light-manual-add.png) · [Dark](mobile-390-dark-manual-add.png) | [Light](mobile-390-light-mixed-board.png) · [Dark](mobile-390-dark-mixed-board.png) |

- The light picker shows the loaded fictional book cover. The dark picker shows the missing-cover fallback and keyboard focus on the year field. On mobile, the form fields stack alongside the narrower preview and all three tabs and the Done action fit the viewport.
- Saved-board captures show the custom book first in a tier with provider items. The custom label and year fit on their own line, the covers stay aligned and Move actions remain visible above the mobile navigation. A follow-up mobile run passed both custom-media scenarios and captured the tier heading below the sticky Save bar.
- Responsive assertions also checked the authenticated editor and Manual Add dialog at 320px and 768px.

## Warnings and limitations

- Initial browser runs exposed a fixture that opened in Light mode and a title locator that also matched the board editor. The test now checks the active theme and scopes the title lookup to the dialog. The first sandboxed run also left its managed Vite child listening on the test port. After verifying that process belonged to the run, it was stopped and the suite reran with Windows process teardown available.
- Playwright logged a non-blocking `NO_COLOR` and `FORCE_COLOR` warning. The default-gate smoke check intentionally navigated to the disabled route and logged Vue Router's no-match warning. Unit test Vite servers reported contention on the HMR port, and their assertions passed. An initial PHP test helper used unsupported rest destructuring and failed syntax validation. The corrected helper passed the guarded suite, whose logs include intentional negative-path failures from provider and storage doubles.
- Custom media is scoped to the selected board. The browser loads covers directly from the supplied HTTPS host, so preview availability depends on that host and the browser. Browser QA used synthetic data. Physical-device touch, screen-reader output, MySQL 8, staging deployment and independent live-browser QA remain unverified.
