# Headless UI QA

Choose browser checks by risk under [AGENTS.md](../AGENTS.md). Use a focused spec or scenario for a changed flow. Add desktop/mobile or theme coverage when layout or input behavior changes. Run the full browser suite when shared UI behavior or release risk warrants it.

## Setup and commands

Use Node.js 24.15+. Install locked dependencies and Chromium Headless Shell if missing.

```sh
npm ci
npm run test:ui:install
```

Run only the relevant selection. `npm test` runs Node unit tests separately from Playwright.

```sh
npm run test:ui -- tests/ui/smoke.spec.js
npm run test:ui -- --project=mobile --grep "mocked book"
npm run test:ui
```

The last command runs the complete browser suite. For enabled Tier Lists tests, set `MYFUNLIST_UI_TEST_TIER_LISTS=true` before running `npm run test:ui -- tests/ui/tierListsIntegration.spec.js`. [Tier Lists test setup](TIER_LISTS_DESIGN.md#phase-5-authenticated-frontend-integration)

## Isolation and failure handling

- [Playwright configuration](../playwright.config.js) starts a dedicated Vite server on `127.0.0.1:4179` and refuses to reuse an existing server. If the port is occupied, identify the process or report the blocker. Do not stop unrelated processes or change the target to work around isolation. The [test Vite configuration](../vite.ui.config.js) reads no private dotenv files and has no PHP/MySQL backend or API proxy.
- Use fresh Chromium headless contexts. The default projects use 1440×900 desktop and 390×844 touch emulation. Add other viewports when the change warrants it. Never use headed, debug or Playwright UI mode, `PWDEBUG`, codegen, visible windows, existing sessions or persistent profiles. Report a headless launch failure without switching to a visible browser.
- Use the [shared fixture](../tests/ui/fixtures.js) for synthetic sessions, data and assets. It blocks unexpected traffic and permits exact mocked method/path responses. Do not bypass it with `route.fetch`, direct API clients, real accounts, live providers, databases, staging or production. Open Library is off by default. Explicit synthetic harnesses may use mocked pilot responses without activating the provider.
- Expect only the failures declared by the fixture for specific requests. Report unexpected requests, HTTP failures, console/page errors and runner teardown failures. Review and sanitize failure details before sharing.

## Optional evidence

Record the selected checks, outcomes and material limits in the PR. For a layout regression, inspect the affected viewport or theme and capture only what helps review. Routine output stays ignored under `test-results/`.

To export selected suite-generated screenshots, set `QA_REVIEW_TASK` to a fresh lowercase hyphenated slug and run the relevant spec. The fixture writes to `qa/reviews/<task-name>/` without overwriting existing images.

```powershell
$env:QA_REVIEW_TASK = 'your-task-name'
try { npm run test:ui -- tests/ui/smoke.spec.js } finally { Remove-Item Env:QA_REVIEW_TASK }
```

When a detailed review is warranted or requested, add a sanitized `report.md` with the commit, commands, results, viewports, visual findings and reproducible failures. Inspect each shared image. Keep credentials, cookies, sensitive URLs, personal data, raw logs/traces, browser profiles and large generated reports out of Git. Preserve historical evidence and never reuse its paths. Archive and remove only new temporary evidence before an approved merge unless the owner approves retention.

Report local mocked browser results separately from staging HTTP or independent live-browser QA. Loopback checks cover the fixture-driven UI. They leave real provider behavior, backend persistence, physical-device input and screen-reader acceptance to their own checks.
