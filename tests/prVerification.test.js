import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { classifyChanges } from '../scripts/ci/classify-pr.mjs'

const docs = { frontend: false, backend: false, database: false }
const frontend = { ...docs, frontend: true }
const backend = { ...docs, backend: true }
const database = { ...backend, database: true }
const all = { ...database, frontend: true }

test('PR verification matches docs, frontend, provider, migration and authentication risk', () => {
  for (const [paths, expected] of [
    [['PROJECT_CONTEXT.md', 'docs/DEVELOPMENT.md'], docs],
    [['src/views/DiscoverView.vue', 'tests/auth.test.js'], frontend],
    [['backend/src/Provider/TmdbAdapter.php'], backend],
    [['backend/database/migrations/013_example.php'], database],
    [['backend/src/Provider/OpenLibraryStateStore.php'], database],
    [['backend/src/Auth/AuthService.php'], all],
    [['.github/workflows/verify-pr.yml'], all],
    [['unclassified/新しい設定'], all],
    [['backend/src/Provider/TmdbAdapter.php', 'src/main.js'], { ...backend, frontend: true }],
  ]) assert.deepEqual(classifyChanges(paths), expected)
})

test('renames count both paths and deletions still trigger the removed implementation checks', () => {
  assert.deepEqual(classifyChanges(['docs/old.md', 'src/new.js']), frontend)
  assert.deepEqual(classifyChanges(['backend/database/migrations/012_add_user_session_version.php', 'docs/archive.md']), database)
  assert.deepEqual(classifyChanges(['backend/src/Auth/AuthService.php']), all)
  const detector = readFileSync(new URL('../scripts/ci/classify-pr.mjs', import.meta.url), 'utf8')
  assert.match(detector, /'--name-only', '--no-renames', '-z'/)
  assert.match(detector, /'merge-base', '--is-ancestor'/)
})

test('PR verification runs without staging credentials and staging does not cancel active deployment', () => {
  const pr = readFileSync(new URL('../.github/workflows/verify-pr.yml', import.meta.url), 'utf8')
  const deploy = readFileSync(new URL('../.github/workflows/deploy-staging.yml', import.meta.url), 'utf8')
  assert.match(pr, /pull_request:/)
  assert.doesNotMatch(pr, /pull_request_target|secrets\.|STAGING_SSH|deploy-staging/)
  assert.match(pr, /name: PR verification/)
  assert.match(pr, /mariadb:11\.8\.9@sha256:/)
  assert.match(pr, /cancel-in-progress: true/)
  assert.match(deploy, /cancel-in-progress: false/)
  assert.match(deploy, /configure-preflight-ssh\.mjs/)
  assert.match(deploy, /secrets\.STAGING_SSH_HOST_KEY/)
  assert.doesNotMatch(deploy, /ssh-keyscan|migrate\.php/)
})
