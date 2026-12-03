# Working in MyFunList

Read [Project context](PROJECT_CONTEXT.md) before editing. Use current code and tests as the source of truth, and consult only the guides relevant to the change.

- Keep changes focused and preserve working behavior. Use Vue 3, JavaScript, plain CSS and the existing PHP 8.2+ REST API with PDO/MySQL/MariaDB. Backend changes must be in scope. Get approval for architecture changes, TypeScript or new frameworks. Add dependencies only when needed.
- Write user-facing explanations, identifiers and Conventional Commits in English. Write useful code comments in Dutch.

## Choose checks by risk

| Change | Verification |
| --- | --- |
| Documentation only | Check claims, commands, Markdown, links and the docs-only diff. Skip application tests. |
| Isolated fix | Run the smallest relevant regression checks. Lint changed PHP. Check affected visuals in headless Chromium when useful. Build if the change can affect the build or bundled behavior. |
| Feature or shared behavior | Run affected unit, PHP/API or provider suites and targeted headless flows. Build for frontend features. Expand to full suites when the regression surface warrants it. |
| Auth, ownership, migrations, persistence, provider budgets, concurrency or deployment | Cover relevant failure cases and broader regressions. Use guarded database tests for schema or persistence changes. Add independent review or CI when the risk warrants it or the owner requests it. |

Avoid rerunning passing checks without a change in code, environment, risk or evidence. Existing deployment CI remains required. Report checks run, failures and material limits, distinguishing automated tests, local browser QA, staging HTTP checks and independent live-browser QA.

Use [Headless UI QA](docs/HEADLESS_UI_QA.md) for browser checks. Use only fresh, isolated headless Chromium contexts, synthetic fixtures, a dedicated loopback server and blocked unexpected external requests. Keep Open Library off outside explicit synthetic harnesses. Never use a visible browser, headed/debug/UI mode, desktop input automation, an existing session, a persistent profile, real accounts, live providers or staging/production. Report headless failures.

A short PR summary and actual check results suffice for routine work. Detailed QA reports, checked-in screenshots and extra CI are optional. Share evidence when requested or useful for a substantial review or reproducible failure. Inspect images before sharing and sanitize outputs. Preserve historical reports, measurements, screenshots and archives. Archive and remove only new temporary evidence before an approved merge unless the owner approves retention.

Update [Project context](PROJECT_CONTEXT.md) for meaningful current-state or architectural changes. Record milestones in [Project history](docs/PROJECT_HISTORY.md).

## Security, data and releases

- Preserve authentication, sessions, CSRF, account ownership, API contracts and provider trust/rate-limit boundaries. Keep secrets, real environment files, private data and backups out of Git and logs. Every `VITE_` value is browser-visible.
- Never run destructive migrations, resets, schema rebuilds or database integration tests on development, staging or production data. Database-writing tests, including `composer test`, require explicit `APP_ENV=testing`, exact `DB_DATABASE=myfunlist_test`, a loopback host and an isolated disposable database. Standard verification uses MariaDB 11.8.9, `utf8mb4_unicode_ci`, native PDO and UTC. Prefer the guarded PR CI job for broad database verification. [Development](docs/DEVELOPMENT.md#database-and-http-tests)
- Fetch `origin/main` and use the requested review branch, or start `review/<task-name>` from current `origin/main`. Preserve unrelated work using a separate worktree when needed. After relevant checks pass, commit and push the scoped changes to the review branch and open a PR. Never commit or push directly to `main`. Force-push or rewrite history only if explicitly requested.
- Merge and deployment require explicit owner approval. Merging to `main` triggers staging deployment. Follow [Deployment](docs/DEPLOYMENT.md) for target, private backup and migration checks. Stop on unexpected migration state or failure. Verify the deployed workflow result separately. Branch deletion requires a verified merge and separate approval.
