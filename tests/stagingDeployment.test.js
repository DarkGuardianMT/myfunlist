import assert from 'node:assert/strict'
import { execFileSync, spawnSync } from 'node:child_process'
import { copyFileSync, existsSync, mkdirSync, mkdtempSync, readFileSync, renameSync, rmSync, symlinkSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { gzipSync } from 'node:zlib'
import test from 'node:test'

const releaseScript = fileURLToPath(new URL('../scripts/deploy/staging-release.sh', import.meta.url))
const verifier = fileURLToPath(new URL('../scripts/deploy/verify-https.php', import.meta.url))
const workflow = fileURLToPath(new URL('../.github/workflows/deploy-staging.yml', import.meta.url))
const migrationVerifier = fileURLToPath(new URL('../scripts/deploy/staging-additive-migration.php', import.meta.url))
const migrationScript = fileURLToPath(new URL('../scripts/deploy/staging-additive-migration.sh', import.meta.url))
const approvedMigration = '015_create_pending_signups'
const linuxOnly = { skip: process.platform !== 'linux' && 'Requires Linux deployment tools' }

test('the documented mail launcher blocks unresolved deployments and bounds worker lock time', linuxOnly, context => {
  const home = mkdtempSync(join(tmpdir(), 'myfunlist-mail-launcher-'))
  context.after(() => rmSync(home, { recursive: true, force: true }))
  const guide = readFileSync(new URL('../docs/DEPLOYMENT.md', import.meta.url), 'utf8').replaceAll('\r\n', '\n')
  const section = guide.split('## Account Recovery mail\n')[1]
  const example = section.match(/```sh\n([\s\S]*?)\n```/)[1]
  const launcher = example.replace('/path/to/php', '/bin/sh')
  const deploymentLock = join(home, '.myfunlist-deploy.lock')
  const mailLock = join(home, '.myfunlist-account-mail.lock')
  const state = join(home, 'myfunlist-deployment-active')

  const bin = join(home, 'myfunlist-stage', 'backend', 'bin')
  mkdirSync(bin, { recursive: true })
  writeFileSync(join(bin, 'account-mail.php'), [
    'if /usr/bin/flock -n "$HOME/.myfunlist-deploy.lock" /bin/true ||',
    '   /usr/bin/flock -n "$HOME/.myfunlist-account-mail.lock" /bin/true; then exit 90; fi',
    'if [ "${1-}" = --stall ]; then exec sleep 3; fi',
    'echo "Worker ran $*"',
  ].join('\n'))

  const run = (script, argument, busyLock, expected, message, stdout = '') => {
    const command = ['/bin/sh', '-c', script, 'mail-launcher', argument]
    const [executable, ...args] = busyLock ? ['/usr/bin/flock', '-n', busyLock, ...command] : command
    const result = spawnSync(executable, args, { env: { ...process.env, HOME: home }, encoding: 'utf8', timeout: 5000 })
    assert.ifError(result.error)
    assert.equal(result.status, expected, result.stderr)
    assert.equal(result.stderr.trim(), message)
    assert.equal(result.stdout.trim(), stdout)
  }

  run(launcher, '--scheduled', deploymentLock, 75, 'Account mail skipped: deployment lock unavailable.')
  mkdirSync(state)
  run(launcher, '--scheduled', null, 1, 'Account mail blocked: staging deployment state needs operator review.')
  renameSync(state, join(home, 'myfunlist-previous-release'))
  symlinkSync(join(home, 'missing-state'), state)
  run(launcher, '--scheduled', null, 1, 'Account mail blocked: staging deployment state needs operator review.')
  rmSync(state)
  run(launcher, '--scheduled', mailLock, 75, 'Account mail skipped: worker lock unavailable.')

  const quickDeadline = launcher.replace(' -k 5s 45s ', ' -k 0.1s 0.1s ')
  assert.notEqual(quickDeadline, launcher, 'The staging launcher must bound the overall PHP process.')
  run(quickDeadline, '--stall', null, 124, 'Account mail stopped by the runtime deadline.')
  run(launcher, '--scheduled', null, 0, '', 'Worker ran --scheduled')
})

test('migration verifier fails closed unless called with arguments or explicitly loaded as a library', () => {
  const result = spawnSync('php', ['-r', 'require $argv[1];', migrationVerifier], { encoding: 'utf8' })
  assert.ifError(result.error)
  assert.equal(result.status, 2, result.stderr)
})

test('the retired socket restore phase fails before reading staging configuration', () => {
  const result = spawnSync('php', [migrationVerifier, 'restore', approvedMigration, 'candidate', 'live', 'pin', 'private', 'backup'], {
    encoding: 'utf8',
  })
  assert.ifError(result.error)
  assert.equal(result.status, 2, result.stderr)
  assert.equal(result.stdout, '')
})

test('an unapproved migration is rejected before reading staging configuration', () => {
  const result = spawnSync('php', [migrationVerifier, 'migrate', '014_add_account_recovery',
    'candidate', 'live', 'pin', 'private', 'backup', 'state'], { encoding: 'utf8' })
  assert.ifError(result.error)
  assert.equal(result.status, 2, result.stderr)
  assert.equal(result.stdout, '')
})

test('managed restore accepts table rows and rejects SQL outside the pinned table definitions', context => {
  const directory = mkdtempSync(join(tmpdir(), 'myfunlist-restore-sql-'))
  context.after(() => rmSync(directory, { recursive: true, force: true }))
  const archive = join(directory, 'fixture.sql.gz')
  const ddl = [
    'CREATE TABLE `users` (',
    '  `id` bigint(20) NOT NULL,',
    '  `payload` varbinary(8) NOT NULL',
    ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
  ].join('\n')
  const fixture = [
    '/*M!999999\\- enable the sandbox mode */ ',
    '/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;',
    '/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;',
    ddl.replace('DEFAULT CHARSET', 'AUTO_INCREMENT=12 DEFAULT CHARSET') + ';',
    "INSERT INTO `users` VALUES (1,'a\\'b');",
    'INSERT INTO `users` VALUES (2,0x89504E4700FF);',
    '/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;',
    '/*M!100616 SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY */;',
    '-- Dump completed on 2026-12-15 0:00:00',
    '',
  ]
  const check = sql => {
    writeFileSync(archive, gzipSync(sql))
    return spawnSync('php', ['-r', String.raw`
      define('MYFUNLIST_STAGING_MIGRATION_LIBRARY', true);
      require $argv[1];
      try {
          $statements = iterator_to_array(managedRestoreStatements($argv[2], json_decode($argv[3], true)));
          exit(count($statements) === 3 ? 0 : 2);
      } catch (RuntimeException) {
          exit(1);
      }
    `, migrationVerifier, archive, JSON.stringify({ users: ddl })], { encoding: 'utf8' })
  }
  const run = check(fixture.join('\n'))
  assert.ifError(run.error)
  assert.equal(run.status, 0, run.stderr)
  const escapedRow = fixture.join('\n').replace('0x89504E4700FF', "'" + '\\nX'.repeat(1_000_000) + "'")
  assert.equal(check(escapedRow).status, 0)
  for (const statement of [
    'USE `other`;',
    '/*!100000 USE `other` */;',
    '/*M!100000 USE `other` */;',
    'INSERT INTO `other`.`users` VALUES (1,0x00);',
    'INSERT INTO `users` VALUES (1,(SELECT payload FROM `other`.`users`));',
    'INSERT INTO `users` VALUES (1,0x00); DROP TABLE `other`.`users`;',
    'INSERT INTO `users` VALUES (1,LOAD_FILE(0x2F));',
    'INSERT INTO `users` VALUES (1,0x00) /* comment */;',
    'DROP TABLE `users`;',
  ]) {
    assert.equal(check([...fixture.slice(0, 5), statement, ...fixture.slice(5)].join('\n')).status, 1, statement)
  }
  assert.equal(check(fixture.join('\n').replace('varbinary(8)', 'blob')).status, 1)
  assert.equal(check(fixture.slice(0, -2).join('\n') + '\n').status, 1)
})

test('managed restore accepts the dedicated name and requires literal grants on that database', () => {
  const usage = 'GRANT USAGE ON *.* TO `restore`@`localhost`'
  const required = 'GRANT SELECT, INSERT, CREATE ON `u123456789\\_restore`.* TO `restore`@`localhost`'
  const check = (grants, expected, database = 'u123456789_restore', liveDatabase = 'u123456789_staging') => {
    const result = spawnSync('php', ['-r', String.raw`
      define('MYFUNLIST_STAGING_MIGRATION_LIBRARY', true);
      require $argv[1];
      echo validManagedRestoreName($argv[3], $argv[4])
        && managedRestoreGrants(json_decode($argv[2], true), $argv[3]) ? 'yes' : 'no';
    `, migrationVerifier, JSON.stringify(grants), database, liveDatabase], { encoding: 'utf8' })
    assert.ifError(result.error)
    assert.equal(result.status, 0, result.stderr)
    assert.equal(result.stdout, expected)
  }
  check([usage, required], 'yes')
  check([usage, required.replace('u123456789\\_restore', 'restore')], 'yes', 'restore')
  check([usage, required.replace('_restore', '_restore014')], 'yes', 'u123456789_restore014')
  check([usage, required], 'no', 'u123456789_restore', 'U123456789_RESTORE')
  check([usage, required.replace('\\_', '_')], 'no')
  check([usage, required.replace('SELECT', 'SELECT, DROP')], 'no')
  check([usage, required.replace('u123456789\\_restore', 'other')], 'no')
  check([usage, required.replace('u123456789\\_restore', 'u123456789\\_restore2')], 'no', 'u123456789_restore2')
  check([usage, required + ' WITH GRANT OPTION'], 'no')
  check([usage, required, 'GRANT reader TO `restore`@`localhost`'], 'no')
  check([usage, required, 'GRANT SELECT ON *.* TO `restore`@`localhost`'], 'no')
})

test('migration backup suppresses dump autocommit statements when supported and keeps a transactional snapshot', linuxOnly, context => {
  const script = String.raw`
set -euo pipefail
source "$1"
home=$2
migration_private="$home/private"
migration_backup="$home/backup"
mkdir "$migration_private"
migration_php() {
  printf 'fixture-identity\n' > "$home/myfunlist-staging-database.identity"
  printf 'fixture_db\n' > "$migration_private/database"
  printf 'SELECT 1;\n' > "$migration_private/identity.sql"
  printf 'users\n' > "$migration_private/tables"
  printf '0\n' > "$migration_private/required-kib"
  touch "$migration_private/client.cnf"
}
mariadb() {
  cat >/dev/null
  printf 'fixture-identity\n'
}
mariadb-dump() {
  if [[ "$*" == '--no-defaults --help' ]]; then
    if [[ "$SUPPORTS_NO_AUTOCOMMIT" == yes ]]; then
      printf '  --no-autocommit     Wrap inserts in transactions.\n'
    fi
    return
  fi
  printf '%s\n' "$@" > "$home/dump-options"
  printf 'CREATE TABLE \x60users\x60 (\n  id INT\n);\n-- Dump completed on fixture\n'
}
take_migration_backup
`
  for (const supported of ['yes', 'no']) {
    const home = mkdtempSync(join(tmpdir(), 'myfunlist-dump-options-'))
    context.after(() => rmSync(home, { recursive: true, force: true }))
    const result = spawnSync('bash', ['-c', script, 'test', migrationScript, home], {
      encoding: 'utf8', env: { ...process.env, SUPPORTS_NO_AUTOCOMMIT: supported },
    })
    assert.ifError(result.error)
    assert.equal(result.status, 0, result.stderr)
    const options = readFileSync(join(home, 'dump-options'), 'utf8').trim().split('\n')
    assert.ok(options.includes('--single-transaction'))
    assert.equal(options.includes('--skip-no-autocommit'), supported === 'yes')
  }
})

test('manual preparation gates the backup on the managed target and the import on the archive checksum', linuxOnly, context => {
  const script = String.raw`
set -euo pipefail
source "$1"
home=$2
input="$home/incoming"
mkdir "$input"
checkout="$home/checkout"
previous=old
release=new
run=1-1
migration_number=015
migration_version=015_create_pending_signups
say_error() { echo "$*" >&2; }
git() {
  if [[ "$3" == diff ]]; then
    if [[ "$FAILURE" == diff ]]; then
      printf 'M\tbackend/database/migrations/014_add_account_recovery.php\n'
    fi
    printf 'A\tbackend/database/migrations/015_create_pending_signups.php\n'
  fi
}
probe_pending_migration() { echo preflight; }
migration_php() {
  echo "$1"
  [[ "$1" != managed-target || "$FAILURE" != target ]]
}
take_migration_backup() {
  echo backup
  mkdir "$migration_backup"
  (
    cd "$migration_backup"
    printf 'fixture' > database.sql.gz
    sha256sum database.sql.gz > database.sql.gz.sha256
    if [[ "$FAILURE" == archive ]]; then printf 'changed' > database.sql.gz; fi
  )
}
prepare_migration
`
  for (const [failure, status, steps] of [
    ['diff', 1, []],
    ['target', 1, ['preflight', 'managed-target']],
    ['archive', 1, ['preflight', 'managed-target', 'backup']],
    ['', 0, ['preflight', 'managed-target', 'backup', 'managed-restore']],
  ]) {
    const home = mkdtempSync(join(tmpdir(), 'myfunlist-managed-gate-'))
    context.after(() => rmSync(home, { recursive: true, force: true }))
    const result = spawnSync('bash', ['-c', script, 'test', migrationScript, home], {
      encoding: 'utf8', env: { ...process.env, FAILURE: failure },
    })
    assert.ifError(result.error)
    assert.equal(result.status, status, result.stderr)
    assert.deepEqual(result.stdout.trim().split('\n').filter(Boolean), steps)
    if (failure === 'diff') assert.match(result.stderr, /must add migration 015 only/)
  }
})

function fixture(context, { migrationChange = false, migrationRollout = false } = {}) {
  const home = mkdtempSync(join(tmpdir(), 'myfunlist-deploy-'))
  context.after(() => rmSync(home, { recursive: true, force: true }))
  const checkout = join(home, 'checkout')
  const web = join(home, 'web')
  const input = join(home, 'myfunlist-incoming-1-1')
  const executables = join(home, 'bin')
  for (const dir of ['checkout/backend/bin', 'checkout/backend/database/migrations', 'web/api', 'web/assets',
    'myfunlist-incoming-1-1/dist/assets', 'bin']) mkdirSync(join(home, dir), { recursive: true })
  const put = (path, value) => writeFileSync(join(home, path), value)
  const read = path => readFileSync(join(home, path), 'utf8')
  const git = (...args) => execFileSync('git', args, { cwd: checkout, encoding: 'utf8' }).trim()
  git('init', '-q', '-b', 'main')
  git('config', 'user.name', 'Synthetic fixture')
  git('config', 'user.email', 'fixture@example.test')
  put('checkout/backend/code.php', '<?php // previous code')
  put('checkout/backend/bin/verify-schema.php', `<?php
    if (in_array(getenv('FAIL_ACTIVATION'), ['cover-budget', 'cover-binlog'], true)) {
        fwrite(STDERR, 'Candidate cover prerequisite failed.');
        exit(1);
    }
  `)
  put('checkout/backend/database/migrations/001_fixture.php', '<?php return ["fixture"];')
  git('add', 'backend')
  git('commit', '-qm', 'previous')
  const previous = git('rev-parse', 'HEAD')
  put('checkout/backend/code.php', '<?php // candidate code')
  if (migrationChange) {
    put('checkout/backend/database/migrations/002_fixture.php', '<?php return ["new fixture"];')
    git('add', 'backend/database/migrations')
  }
  if (migrationRollout) {
    put('checkout/backend/database/migrations/015_create_pending_signups.php', '<?php return ["new fixture"];')
    git('add', 'backend/database/migrations')
  }
  git('commit', '-qam', 'candidate')
  const release = git('rev-parse', 'HEAD')
  git('clone', '-q', '--bare', '.', join(home, 'origin'))
  git('remote', 'add', 'origin', join(home, 'origin'))
  git('reset', '--hard', previous)

  mkdirSync(join(checkout, 'backend/vendor'))
  mkdirSync(join(checkout, 'backend/var'))
  put('checkout/backend/.env', 'PRIVATE_FIXTURE')
  put('checkout/backend/var/session', 'persistent session')
  put('checkout/backend/vendor/version', 'old dependencies')
  writeFileSync(join(home, 'myfunlist-staging-database.identity'), 'synthetic identity', { mode: 0o600 })
  put('web/api/index.php', 'existing bridge')
  put('web/.htaccess', 'original rules')
  put('web/index.html', migrationRollout ? `<meta name="myfunlist-release" content="${previous}">` : 'old application')
  if (migrationRollout) {
    put('checkout/backend/.release', previous)
    put('myfunlist-incoming-1-1/staging-additive-migration.php', '<?php // shell fixture')
    put('myfunlist-incoming-1-1/staging-additive-migration.sh', `
prepare_migration() {
  test "$FAIL_ACTIVATION" != backup || { say_error 'Fixture backup failed'; return 1; }
  cmp -s "$web/.htaccess" <(printf 'original rules')
  echo 'Fixture backup and restore verified'
}
migrate_under_gate() {
  gate_is_live
  test "$(git -C "$checkout" rev-parse HEAD)" = "$previous"
  case "$FAIL_ACTIVATION" in
    coverage|drift) say_error 'Fixture restore does not cover drained staging'; return 1 ;;
  esac
  printf 'started' > "$state/migration-015-started"
  test "$FAIL_ACTIVATION" != migration || { say_error 'Fixture migration failed'; return 1; }
  printf 'verified' > "$state/migration-015-verified"
}
probe_pending_migration() {
  test "$FAIL_ACTIVATION" != drift
}
`)
  }
  put('web/assets/main-12345678.js', 'old asset')
  put('myfunlist-incoming-1-1/dist/assets/main-87654321.js', 'new asset')
  put('myfunlist-incoming-1-1/dist/index.html', `<meta name="myfunlist-release" content="${release}">`)
  copyFileSync(verifier, join(input, 'verify-https.php'))
  function shellProgram(name, body) {
    writeFileSync(join(executables, name), `#!/bin/bash\nset -eu\n${body}\n`, { mode: 0o700 })
  }
  shellProgram('sleep', 'exit 0')
  shellProgram('composer', `
if [[ "$2" == install ]]; then
  working=$(printf '%s' "$1" | cut -d= -f2-)
  mkdir "$working/vendor"
  printf 'new dependencies' > "$working/vendor/version"
fi`)
  shellProgram('curl', `
out= private=no target=
while (( $# )); do
  case "$1" in
    --output) out=$2; shift ;;
    --header) [[ "$2" != @* ]] || private=yes; shift ;;
    --connect-timeout|--max-time|--write-out) shift ;;
    https:*) target=$1 ;;
  esac
  shift
done
if [[ "$private" == no ]] && grep -q 'staged activation' "$FIXTURE_WEB/.htaccess"; then
  printf 503
elif [[ "$target" == */auth/me ]]; then
  printf 401
elif [[ "$target" == */api/v1/health ]]; then
  stamp="$FIXTURE_CHECKOUT/backend/.release"
  if [[ -f "$stamp" ]]; then
    value=$(cat "$stamp")
    if [[ "$FAIL_ACTIVATION" == backend ]]; then value=wrong; fi
    printf '{"data":{"status":"ok","release":"%s"}}' "$value" > "$out"
  else
    printf '{"data":{"status":"ok"}}' > "$out"
  fi
  printf 200
elif [[ "$target" == */pilot/open-library/search ]]; then
  printf '{"error":{"code":"validation_error"}}' > "$out"
  printf 422
elif [[ "$target" == */account/email-verification ]]; then
  if [[ "$FAIL_ACTIVATION" == recovery ]]; then printf 401; else printf 404; fi
elif [[ "$target" == */api/v1/auth/register* ]]; then
  if [[ "$FAIL_ACTIVATION" == signup ]]; then printf 405; else printf 404; fi
else
  if [[ "$FAIL_ACTIVATION" == frontend && -f "$FIXTURE_CHECKOUT/backend/.release" ]]; then
    printf 'stale frontend' > "$out"
  else
    cp "$FIXTURE_WEB/index.html" "$out"
  fi
  printf 200
fi`)
  function deploy(candidate, fail = 'no', expectedPrevious = '') {
    return spawnSync('bash', ['-c', `
      source "$RELEASE_SCRIPT"
      home="$FIXTURE_HOME" checkout="$FIXTURE_CHECKOUT" web="$FIXTURE_WEB" origin=https://fixture.invalid
      if [[ -n "$2" ]]; then deploy "$1" public 1-1 "$2" "$3"; else deploy "$1" public 1-1; fi
    `, 'fixture', candidate, expectedPrevious, approvedMigration], {
      encoding: 'utf8',
      timeout: 20000,
      env: { ...process.env, PATH: `${executables}:${process.env.PATH}`, RELEASE_SCRIPT: releaseScript,
        FIXTURE_HOME: home, FIXTURE_CHECKOUT: checkout, FIXTURE_WEB: web, FAIL_ACTIVATION: fail },
    })
  }
  function deployThroughWorkflow(expectedPrevious = '') {
    const runner = join(home, 'runner')
    renameSync(input, runner)
    const runnerScripts = join(runner, 'scripts/deploy')
    mkdirSync(runnerScripts, { recursive: true })
    renameSync(join(runner, 'verify-https.php'), join(runnerScripts, 'verify-https.php'))
    if (expectedPrevious) {
      for (const file of ['staging-additive-migration.sh', 'staging-additive-migration.php']) {
        renameSync(join(runner, file), join(runnerScripts, file))
      }
    }
    // Alleen de locaties veranderen. Het echte Bash-ingangspunt en de uitrol blijven intact.
    const script = readFileSync(releaseScript, 'utf8')
      .replace('home=/home/u403470553', 'home="$FIXTURE_HOME"')
      .replace('checkout=$home/myfunlist-stage', 'checkout=$home/checkout')
      .replace(/^  web=.*$/m, '  web=$home/web')
      .replace(/^  origin=.*$/m, '  origin=https://fixture.invalid')
    writeFileSync(join(runnerScripts, 'staging-release.sh'), script)
    shellProgram('ssh', `
[[ "$1" == -F && "$2" == "$RUNNER_TEMP/staging-preflight/config" && "$3" == staging ]]
shift 3
command="$*"
exec bash -c "\${command//"$REMOTE_INPUT"/"$FIXTURE_INPUT"}"`)
    shellProgram('rsync', `
[[ "$1" == -rtz && "$2" == -e && "$3" == "ssh -F $RUNNER_TEMP/staging-preflight/config" ]]
shift 3
[[ "\${!#}" == "staging:$REMOTE_INPUT/" ]]
cp -R -- "\${@:1:$#-1}" "$FIXTURE_INPUT/"`)
    shellProgram('flock', `
[[ "$(stat -c %a "$FIXTURE_INPUT")" == 700 ]]
[[ "$(stat -c %a "$FIXTURE_INPUT/staging-release.sh")" == 600 ]]
exec /usr/bin/flock "$@"`)
    const step = readFileSync(workflow, 'utf8').replaceAll('\r\n', '\n').match(
      /^ {6}- name: Prepare and activate the verified release\n {8}run: \|\n((?:(?: {10}.*)?\n)+)/m,
    )
    assert.ok(step, 'missing staging activation step')
    return spawnSync('bash', ['-c', step[1].replace(/^ {10}/gm, '')], {
      cwd: runner,
      encoding: 'utf8',
      timeout: 20000,
      env: {
        ...process.env, PATH: `${executables}:${process.env.PATH}`, RUNNER_TEMP: runner,
        GITHUB_SHA: release, GITHUB_RUN_ID: '1', GITHUB_RUN_ATTEMPT: '1', OPEN_LIBRARY_EXPECTED_ACCESS_MODE: 'public',
        GITHUB_EVENT_NAME: expectedPrevious ? 'workflow_dispatch' : 'push',
        APPROVED_MAIN_SHA: release, APPROVED_STAGING_SHA: expectedPrevious, APPROVED_MIGRATION: approvedMigration,
        REMOTE_INPUT: '/home/u403470553/myfunlist-incoming-1-1', FIXTURE_INPUT: input,
        FIXTURE_HOME: home, FIXTURE_CHECKOUT: checkout, FIXTURE_WEB: web, FAIL_ACTIVATION: 'no',
      },
    })
  }
  function verifyPrivateAndPublicFiles() {
    assert.equal(read('checkout/backend/.env'), 'PRIVATE_FIXTURE')
    assert.equal(read('checkout/backend/var/session'), 'persistent session')
    assert.equal(read('web/api/index.php'), 'existing bridge')
    assert.equal(read('web/.htaccess'), 'original rules')
    assert.equal(read('web/assets/main-12345678.js'), 'old asset')
  }
  return { home, put, read, git, previous, release, deploy, deployThroughWorkflow, verifyPrivateAndPublicFiles }
}

test('the Actions activation step runs the uploaded release script in the private incoming directory', linuxOnly, context => {
  const f = fixture(context)
  const result = f.deployThroughWorkflow()
  assert.ifError(result.error)
  assert.equal(result.status, 0, result.stderr)
  assert.equal(f.git('rev-parse', 'HEAD'), f.release)
  assert.equal(f.read('myfunlist-previous-release/run'), '1-1\n')
  assert.equal(f.read('myfunlist-previous-release/previous'), `${f.previous}\n`)
  assert.ok(!existsSync(join(f.home, 'myfunlist-incoming-1-1')))
  f.verifyPrivateAndPublicFiles()
})

test('staging activates a candidate and retains the prior release, bridge, private files and hashed assets', linuxOnly, context => {
  const f = fixture(context)
  const result = f.deploy(f.release)
  assert.equal(result.status, 0, result.stderr)
  assert.equal(f.git('rev-parse', 'HEAD'), f.release)
  assert.equal(f.read('checkout/backend/vendor/version'), 'new dependencies')
  assert.equal(f.read('web/assets/main-87654321.js'), 'new asset')
  assert.match(f.read('web/index.html'), new RegExp(f.release))
  assert.equal(f.read('myfunlist-previous-release/index.previous'), 'old application')
  assert.equal(f.read('myfunlist-previous-release/vendor.previous/version'), 'old dependencies')
  f.verifyPrivateAndPublicFiles()
})

test('obsolete staging candidates are rejected before writes to the live application', linuxOnly, context => {
  const f = fixture(context)
  const result = f.deploy(f.previous)
  assert.equal(result.status, 1, result.stderr)
  assert.match(result.stderr, /no longer origin\/main/)
  assert.equal(f.git('rev-parse', 'HEAD'), f.previous)
  assert.equal(f.read('web/index.html'), 'old application')
  assert.ok(!existsSync(join(f.home, 'myfunlist-deployment-active')))
  f.verifyPrivateAndPublicFiles()
})

for (const prerequisite of ['cover-budget', 'cover-binlog']) {
  test(`an incompatible ${prerequisite} prerequisite aborts before maintenance and cutover`, linuxOnly, context => {
    const f = fixture(context)
    const result = f.deploy(f.release, prerequisite)
    assert.equal(result.status, 1, result.stderr)
    assert.match(result.stderr, /Candidate cover prerequisite failed/)
    assert.equal(f.git('rev-parse', 'HEAD'), f.previous)
    assert.equal(f.read('web/index.html'), 'old application')
    assert.ok(!existsSync(join(f.home, 'myfunlist-deployment-active')))
    assert.ok(!existsSync(join(f.home, 'web/assets/main-87654321.js')))
    f.verifyPrivateAndPublicFiles()
  })
}

for (const component of ['frontend', 'backend']) {
  test(`a mismatched ${component} identity restores compatible application files under maintenance`, linuxOnly, context => {
    const f = fixture(context)
    const result = f.deploy(f.release, component)
    assert.equal(result.status, 1, result.stderr)
    assert.match(result.stderr, new RegExp(`${component} release identity`))
    assert.match(result.stdout, /Previous application files were restored and verified/)
    assert.equal(f.git('rev-parse', 'HEAD'), f.previous)
    assert.ok(!existsSync(join(f.home, 'checkout/backend/.release')))
    assert.equal(f.read('web/index.html'), 'old application')
    assert.equal(f.read('checkout/backend/vendor/version'), 'old dependencies')
    f.verifyPrivateAndPublicFiles()
  })
}

test('a failure after a migration change keeps maintenance and the previous application files for review', linuxOnly, context => {
  const f = fixture(context, { migrationChange: true })
  const result = f.deploy(f.release, 'backend')
  assert.equal(result.status, 1, result.stderr)
  assert.match(result.stderr, /Migration requirements changed/)
  assert.equal(f.git('rev-parse', 'HEAD'), f.release)
  assert.equal(f.read('myfunlist-deployment-active/vendor.previous/version'), 'old dependencies')
  assert.match(f.read('web/.htaccess'), /staged activation/)
})

test('manual migration keeps the original gate provenance and deploys after gated verification', linuxOnly, context => {
  const f = fixture(context, { migrationRollout: true })
  const result = f.deployThroughWorkflow(f.previous)
  assert.ifError(result.error)
  assert.equal(result.status, 0, result.stderr)
  assert.match(result.stdout, /Fixture backup and restore verified/)
  assert.equal(f.git('rev-parse', 'HEAD'), f.release)
  assert.equal(f.read('myfunlist-previous-release/migration-015-verified'), 'verified')
  assert.equal(f.read('myfunlist-previous-release/access.previous'), 'original rules')
  f.verifyPrivateAndPublicFiles()
})

test('a failed manual backup does not enter maintenance or activate files', linuxOnly, context => {
  const f = fixture(context, { migrationRollout: true })
  const result = f.deploy(f.release, 'backup', f.previous)
  assert.equal(result.status, 1, result.stderr)
  assert.match(result.stderr, /Fixture backup failed/)
  assert.equal(f.git('rev-parse', 'HEAD'), f.previous)
  assert.ok(!existsSync(join(f.home, 'myfunlist-deployment-active')))
  f.verifyPrivateAndPublicFiles()
})

test('a coverage mismatch stops before DDL and restores access after verifying the old release and ledger', linuxOnly, context => {
  const f = fixture(context, { migrationRollout: true })
  const result = f.deploy(f.release, 'coverage', f.previous)
  assert.equal(result.status, 1, result.stderr)
  assert.match(result.stderr, /Fixture restore does not cover drained staging/)
  assert.equal(f.git('rev-parse', 'HEAD'), f.previous)
  assert.ok(!existsSync(join(f.home, 'myfunlist-deployment-active')))
  assert.ok(!existsSync(join(f.home, 'myfunlist-incoming-1-1/recovered/migration-015-started')))
  assert.match(result.stdout, /Original access rules restored/)
  f.verifyPrivateAndPublicFiles()
})

test('database drift before DDL leaves maintenance active for recovery', linuxOnly, context => {
  const f = fixture(context, { migrationRollout: true })
  const result = f.deploy(f.release, 'drift', f.previous)
  assert.equal(result.status, 1, result.stderr)
  assert.match(result.stderr, /Migration rollout stopped/)
  assert.equal(f.git('rev-parse', 'HEAD'), f.previous)
  assert.ok(!existsSync(join(f.home, 'myfunlist-deployment-active/migration-015-started')))
  assert.match(f.read('web/.htaccess'), /staged activation/)
})

for (const failure of ['migration', 'recovery', 'signup']) {
  test(`manual rollout retains the gate and evidence on ${failure} failure`, linuxOnly, context => {
    const f = fixture(context, { migrationRollout: true })
    const result = f.deploy(f.release, failure, f.previous)
    assert.equal(result.status, 1, result.stderr)
    assert.match(result.stderr, /Migration rollout stopped/)
    assert.equal(f.git('rev-parse', 'HEAD'), failure === 'migration' ? f.previous : f.release)
    assert.equal(f.read('myfunlist-deployment-active/migration-015-started'), 'started')
    assert.match(f.read('web/.htaccess'), /staged activation/)
  })
}
