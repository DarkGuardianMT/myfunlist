# Working in MyFunList

## Scope and Git

- Use the canonical Git clone (`repository/` in the local workspace). Verify its root, remote, branch, HEAD and working tree. Use the requested branch and PR, or start `review/<task-name>` from verified current `origin/main`.
- Confirm scope and acceptance criteria. Inspect existing code and tests, identify regression risks, and make a focused, complete change. Read [Project context](PROJECT_CONTEXT.md) for the baseline, priorities or feature boundaries. Open only relevant references.
- Preserve unrelated work and isolate it with a worktree if needed. After relevant local checks, commit and push scoped changes and open or update the focused PR. Never commit or push directly to `main`. Rewriting shared history requires an explicit request.
- Keep Vue 3, JavaScript, plain CSS and the PHP 8.2+ REST API with PDO/MySQL/MariaDB. Architecture changes, TypeScript and new frameworks require approval. Add dependencies only as needed. Use English for identifiers, Conventional Commits, technical write-ups and default replies. Write useful code comments in Dutch.

## Verification

- Choose focused [local checks](docs/DEVELOPMENT.md#verification). Lint changed PHP. Build for frontend features and bundle-affecting changes. Expand coverage for shared behavior and failure paths involving auth, ownership, schema, persistence, provider budgets, concurrency or deployment.
- Let GitHub Actions run routine broader checks. Verify planned jobs and `PR verification` at the current PR head and base. Repeat passing checks after material changes in code, environment, risk or evidence. For docs-only work, verify claims, commands, Markdown, links, scope and `git diff --check`. Skip application tests unless technically justified.
- Use only a disposable isolated loopback database for database-writing tests, including `composer test`, with explicit `APP_ENV=testing` and exact `DB_DATABASE=myfunlist_test`. Never run resets or destructive tests on development, staging or production data. Prefer the guarded MariaDB CI job for broad database checks. [Database test procedure](docs/DEVELOPMENT.md#database-and-http-tests)
- Agent UI QA uses the dedicated isolated [headless Chromium suite](docs/HEADLESS_UI_QA.md), with synthetic fixtures and unexpected traffic blocked. Keep Open Library off outside explicit synthetic harnesses. Do not use visible browsers, desktop input automation, existing sessions, real accounts, live providers or live environments for this QA. Report headless failures and distinguish local tests, CI, headless QA, staging HTTP checks and independent live QA.

## Independent PR review

- Use a separate Codex or Claude Code session. Pin base and head SHAs, compare the PR diff with acceptance criteria, inspect relevant code and tests, and check actual CI results. Recheck after a head or base change.
- Keep review read-only. Lead with actionable regressions, security or data risks, and material coverage gaps. Report severity, file and line, trigger and impact. Distinguish blockers from optional improvements and state review limits.

## Security and releases

- Preserve auth, session/CSRF checks, account isolation, API contracts and provider trust and rate limits. Keep secrets, private data, backups and real environment files out of agent context, Git and logs. Every `VITE_` value is browser-visible.
- Merge and deployment require explicit owner approval. Merging to `main` triggers staging deployment. Branch deletion requires a verified merge and separate owner approval.
- Keep staging and production separate. Follow [Deployment](docs/DEPLOYMENT.md) for pinned SSH, independently verified database identity, private backup and restore checks, migration readiness, the HTTPS maintenance gate and request drain, and recovery. Stop on unexpected migration state or failure. Verify the actual workflow and deployed release before reporting success.

## Project records and handoff

- Update [Project context](PROJECT_CONTEXT.md) for meaningful current-state or roadmap changes and [Project history](docs/PROJECT_HISTORY.md) for milestones and decisions. Keep detailed release evidence in history. Fold routine deployment records into the next meaningful implementation PR. A routine rollout alone does not warrant a new docs PR.
- Summarize changes, PR and commit, verification results, and material failures, blockers, limits or assumptions. Follow [QA evidence handling](docs/HEADLESS_UI_QA.md#optional-evidence) for reports and screenshots, and preserve historical reports, images, measurements and archives.
