# Working in MyFunList

Read [PROJECT_CONTEXT.md](PROJECT_CONTEXT.md) for the current baseline. Inspect only the code, tests and specialized documentation relevant to the task. Current implementation and tests are the source of truth; historical reports are not active instructions.

## Scope and conventions

- Keep changes focused and maintainable; preserve working behavior. Do not add unrelated features, refactoring or dependencies.
- Use Vue 3, JavaScript and plain CSS, plus the existing PHP 8.2+ REST API and PDO/MySQL/MariaDB architecture. Change architecture or introduce new frameworks only with explicit approval.
- Use English for user-facing reports, identifiers and concise Conventional Commits; useful code comments are Dutch.
- Treat routine work as the default. Escalate the verification scope when the actual change introduces greater risk, not merely because a PR is being opened.

## Verification proportional to risk

| Task | Required checks |
| --- | --- |
| Documentation only | Check claims, changed Markdown/links and documentation-only diff. No application tests. |
| Small, isolated fix or UI change | Relevant focused tests; build for frontend changes; PHP lint for changed PHP. Inspect the affected UI if visual behavior changes. |
| Feature or broader behavior change | Relevant unit/integration tests, build for frontend changes, affected PHP/provider/API suites and targeted headless tests for changed interactive flows. Expand to full suites when shared behavior or broad regression risk warrants it. |
| High-risk change (auth, ownership, migrations, persistence, shared provider budgets, concurrency or deployment) | Relevant full suites and failure/negative cases; guarded disposable database tests for schema/persistence; targeted browser regressions when applicable. Independent review/CI when warranted by the risk or explicitly requested. |

Use the shortest sufficient verification path. Existing deployment CI remains mandatory and unchanged. Do not weaken tests, disable safeguards or bypass a failing gate. If a check cannot run, say why and report the remaining risk. Do not rerun passing suites solely to produce a second report unless the source, environment, risk or evidence requires it.

Browser tests must follow [Headless UI QA](docs/HEADLESS_UI_QA.md): isolated headless Chromium, dedicated loopback server, fresh contexts, synthetic data and blocked unexpected external requests; no headed/debug/UI mode, persistent profiles, real accounts, live providers or staging/production test target. Keep Open Library disabled except explicit synthetic harness cases. A headless launch failure is reported, not worked around using a visible browser.

A short PR summary and actual test results suffice for ordinary work. Capture and inspect a small number of screenshots when visual changes need evidence; keep them local/ignored unless the owner requests evidence or significant review risk warrants sharing. Create a sanitized separate QA report only for substantial review, reproducible visual failures or explicit requests. Preserve existing evidence and archives; never overwrite or expose private data. For new temporary review evidence, archive and remove it before merge if required by the review, retaining links/results and never deleting historical artifacts.

Report actual automated tests, local browser QA, staging HTTP checks and live-browser acceptance separately. Update PROJECT_CONTEXT.md only for meaningful current-state/architectural changes; put durable historical milestones in [Project history](docs/PROJECT_HISTORY.md), not in routine task reports.

## Non-negotiable security and data rules

- Preserve authentication, session security, CSRF, account ownership, API contracts and provider trust/rate-limit boundaries.
- Keep secrets, real environment files, sessions, database dumps and private data out of Git and logs. Every VITE_ value is browser-visible.
- Never run destructive resets, schema rebuilds or integration tests against development, staging or production data. Database-writing tests (including full Composer tests) require explicit APP_ENV=testing, DB_DATABASE=myfunlist_test, a loopback host and a disposable isolated database.
- Follow [Development](docs/DEVELOPMENT.md) and [Deployment](docs/DEPLOYMENT.md) for setup and approved migrations. Verify the target and private backup before any live schema change. Stop on unexpected migration state or failure.

## Git and releases

- Fetch latest origin/main; create or use the requested review/<task-name> branch. Preserve unrelated work, using a separate worktree if needed. Never commit/push directly to main or force-push/rewrite history without explicit authorization.
- Commit and push scoped work after its relevant checks pass. Open a review PR for meaningful completed tasks; report PR/commit, changes, tests and genuine limitations.
- Merge/deployment require explicit owner approval. Merging into main automatically deploys to staging; verify the workflow and any migration prerequisite. A green build is not a public-launch approval.
- Do not automatically delete branches; separate deletion authorization and verified successful merge are required.

Default Codex effort: Medium for routine tasks, High for genuinely complex or high-risk changes when the owner chooses the setting. Do not turn a small task into a release audit.
