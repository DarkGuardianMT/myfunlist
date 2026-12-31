import test from 'node:test'
import assert from 'node:assert/strict'
import { chmodSync, existsSync, linkSync, mkdirSync, mkdtempSync, readFileSync, realpathSync,
  renameSync, rmSync, symlinkSync, unlinkSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { spawn, spawnSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'
import { flags, runPlan, validateResult } from '../diagnostics/web-worker/runner.mjs'

const helper = fileURLToPath(new URL('./support/web-worker-fixture.php', import.meta.url))
const available = spawnSync('php', ['-r', 'exit(PHP_OS_FAMILY === "Linux" && function_exists("posix_geteuid") ? 0 : 1);'])
const linux = { skip: process.platform !== 'linux' || available.status !== 0
  ? 'Local Linux PHP/POSIX required; no HTTP/server or Hostinger substitute is used.' : false }
const reasons = new Set(['ledger_wait', 'control_wait', 'peer_wait', 'worker_deadline',
  'exclusion_violation', 'injection_failed', 'fixture_failure'])

function processDetails(action, code, reason, started) {
  return { action, durationMs: Math.round(performance.now() - started),
    reason: code === 0 ? 'ok' : reasons.has(reason) ? reason : 'process_failure' }
}

async function fixture(callback, scenario = '') {
  const home = realpathSync(mkdtempSync(join(tmpdir(), 'mfl-web-worker-')))
  chmodSync(home, 0o700)
  for (const name of ['private','public','checkout']) mkdirSync(join(home, name), { mode: 0o700 })
  const config = { version: 1, owner_approved: true, armed: false, issued_at: 1800000000, expires_at: 1800000900,
    expected_sapi: 'fpm-fcgi', endpoint_path: '/fixture', basic_user_hash: 'a'.repeat(64), boundary_secret: 'b'.repeat(64),
    request_key_hash: 'c'.repeat(64), package_hash: 'f'.repeat(64), run_nonce: 'd'.repeat(64),
    fixture_parent: join(home, 'private'), excluded_roots: [join(home, 'public'),join(home, 'checkout')] }
  const root = join(config.fixture_parent, '.myfunlist-web-worker-' + config.run_nonce)
  const processes = []
  const diagnostics = () => JSON.stringify(processes)
  const args = action => ['-d','display_errors=0','-d','log_errors=0',helper,action,scenario]
  const stdio = ['pipe','pipe','pipe','pipe']
  const invoke = (action, override = {}) => {
    const started = performance.now()
    const execution = spawnSync('php', args(action),
      { input: JSON.stringify({ ...config, ...override }), encoding: 'utf8', timeout: 10000, stdio })
    execution.details = processDetails(action, execution.status, execution.output?.[3], started)
    processes.push(execution.details)
    return execution
  }
  const send = (action, timeout) => new Promise(resolveResult => {
    const started = performance.now()
    let body = ''
    let errors = 0
    let reason = ''
    const child = spawn('php', args(action), { stdio })
    const timer = setTimeout(() => child.kill('SIGKILL'), timeout)
    child.on('error', () => { errors++ })
    child.stdin.on('error', () => { errors++ })
    child.stdout.on('data', value => { body += value })
    child.stderr.on('data', value => { errors += value.length })
    child.stdio[3].on('data', value => { reason += value })
    child.on('close', (code, signal) => {
      clearTimeout(timer)
      const uncertain = Boolean(signal) || errors > 0
      const details = processDetails(action, uncertain ? null : code, reason, started)
      processes.push(details)
      resolveResult({ code: code === 0 ? 200 : 503, uncertain, body })
    })
    child.stdin.end(JSON.stringify(config))
  })
  try { return await callback({ home, config, root, invoke, send, diagnostics, processes }) }
  finally {
    // Alleen de eigen tijdelijke lokale sandbox; symlinks worden niet gevolgd.
    rmSync(home, { recursive: true, force: true })
  }
}

function passed(execution) {
  assert.equal(execution.status, 0, JSON.stringify(execution.details))
  assert.equal(execution.stderr, '')
  return JSON.parse(execution.stdout)
}
function failed(execution) {
  assert.equal(execution.status, 1, JSON.stringify(execution.details))
  assert.equal(execution.stderr, '')
  assert.equal(JSON.parse(execution.stdout).status, 'inconclusive')
}

async function successfulPlan({ invoke, send, root, diagnostics }) {
  passed(invoke('prepare'))
  const result = await runPlan(send)
  assert.equal(result.status, 'pass', diagnostics())
  assert.ok(flags.every(name => result[name]), diagnostics())
  assert.equal(existsSync(root), false, diagnostics())
}

test('synthetic file protocol uses concurrent independent local PHP processes and removes every fixture', linux,
  () => fixture(successfulPlan))

test('control record writers recover from a transient shared reader lock', linux,
  () => fixture(successfulPlan, 'control-contention'))

test('bookkeeping stalls and exclusion faults', { ...linux, concurrency: true }, async t => {
  const recoveries = [
    ['holder-stall', 'holder recovers from 400 ms stalls during its ledger writes'],
    ['ready-stall', 'holder recovers when the ready worker stalls 400 ms during its ledger claim'],
    ['contender-pause', 'contender recovers after a 150 ms pause in the forced ack retry'],
    ['contender-late-retry', 'contender attempts the now-free ack lock after an overrun of the retry sleep'],
  ]
  await Promise.all([
    ...recoveries.map(([scenario, name]) => t.test(name, () => fixture(successfulPlan, scenario))),
    t.test('a ledger lock held past the bookkeeping deadline fails closed', () => fixture(async ({
      invoke, send, root, diagnostics, processes,
    }) => {
      passed(invoke('prepare'))
      const response = await send('attest', 5000)
      assert.equal(response.code, 503, diagnostics())
      assert.equal(validateResult(response).status, 'inconclusive', diagnostics())
      const { reason, durationMs } = processes.find(({ action }) => action === 'attest')
      assert.equal(reason, 'ledger_wait', diagnostics())
      assert.ok(durationMs >= 1000, diagnostics())
      assert.equal(existsSync(root), true, diagnostics())
      assert.equal(passed(invoke('offline-cleanup')).status, 'removed', diagnostics())
      assert.equal(existsSync(root), false, diagnostics())
    }, 'ledger-timeout')),
    t.test('a contender acquiring the holder’s lock fails closed', () => fixture(async ({
      invoke, send, root, diagnostics, processes,
    }) => {
      passed(invoke('prepare'))
      const result = await runPlan(send)
      assert.equal(result.status, 'inconclusive', diagnostics())
      assert.equal(processes.find(({ action }) => action === 'contender')?.reason, 'exclusion_violation', diagnostics())
      assert.ok(flags.filter(name => name !== 'cleanup').every(name => result[name] === false), diagnostics())
      assert.equal(result.cleanup, true, diagnostics())
      assert.equal(existsSync(root), false, diagnostics())
    }, 'lost-exclusion')),
  ])
})

test('sequential worker requests cannot establish concurrency or a cross-worker pass', linux, async () => {
  await fixture(async ({ invoke, root }) => {
    passed(invoke('prepare'))
    passed(invoke('attest'))
    failed(invoke('holder'))
    failed(invoke('ready'))
    failed(invoke('contender'))
    const result = passed(invoke('offline-cleanup'))
    assert.equal(result.status, 'removed')
    assert.equal(result.concurrency_confirmed, false)
    assert.equal(existsSync(root), false)
  })
})

test('HTTP-path cleanup refuses an active lease; offline cleanup succeeds only after processes finish', linux, async () => {
  for (const order of [['holder', 'ready'], ['ready', 'holder']]) {
    await fixture(async ({ invoke, send, root, diagnostics }) => {
      passed(invoke('prepare'))
      passed(invoke('attest'))
      // Houd de eventloop vrij voor stdin en processtart, ongeacht de startvolgorde.
      const pending = Object.fromEntries(order.map(action => [action, send(action, 5000)]))
      let holderClosed = false
      const holding = pending.holder.then(result => { holderClosed = true; return result })
      let held
      try {
        assert.equal(validateResult(await pending.ready).status, 'pass', diagnostics())
        assert.equal(holderClosed, false, diagnostics())
        const cleanup = await send('cleanup', 5000)
        assert.equal(cleanup.code, 503, diagnostics())
        assert.equal(validateResult(cleanup).status, 'inconclusive', diagnostics())
        assert.equal(holderClosed, false, diagnostics())
        assert.equal(existsSync(root), true)
        assert.equal(JSON.parse(readFileSync(join(root, 'ledger'), 'utf8')).stage, 'closing')
      } finally {
        // Ook bij een mislukte assertie eerst de worker sluiten, dan pas de sandbox opruimen.
        held = await holding
      }
      assert.equal(held.code, 503, diagnostics())
      assert.equal(validateResult(held).status, 'inconclusive', diagnostics())
      const result = passed(invoke('offline-cleanup'))
      assert.equal(result.cleanup, true)
      assert.equal(result.concurrency_confirmed, false)
      assert.equal(existsSync(root), false)
    })
  }
})

test('wrong inode, hardlink, symlink, unknown content or extra files block cleanup without deletion', linux, async () => {
  for (const fault of ['inode','hardlink','symlink','content','extra']) {
    await fixture(async ({ config, invoke, root }) => {
      passed(invoke('prepare'))
      const target = join(root, 'fixture')
      const saved = join(config.fixture_parent, 'saved')
      if (fault === 'content') writeFileSync(target, 'DO_NOT_TOUCH')
      else if (fault === 'extra') writeFileSync(join(root, 'unrelated'), 'DO_NOT_TOUCH', { mode: 0o600 })
      else {
        renameSync(target, saved)
        if (fault === 'inode') writeFileSync(target, '', { mode: 0o600 })
        if (fault === 'symlink') symlinkSync(saved, target)
        if (fault === 'hardlink') linkSync(saved, target)
      }
      failed(invoke('offline-cleanup'))
      assert.equal(existsSync(root), true)
      if (existsSync(saved)) assert.equal(readFileSync(saved, 'utf8'), '')
    })
  }
})

test('missing ownership proof, public/unsafe parent and existing directory are never repaired or reused', linux, async () => {
  await fixture(async ({ config, invoke, root }) => {
    chmodSync(config.fixture_parent, 0o755)
    failed(invoke('prepare'))
    chmodSync(config.fixture_parent, 0o700)
    failed(invoke('prepare', { excluded_roots: [config.fixture_parent,...config.excluded_roots] }))
    passed(invoke('prepare'))
    failed(invoke('prepare'))
    unlinkSync(join(root, 'owner'))
    failed(invoke('offline-cleanup'))
    assert.equal(existsSync(join(root, 'fixture')), true)
  })
})

test('request cap never resets; exhausted or replayed actions require safe offline removal', linux, async () => {
  await fixture(async ({ invoke, root }) => {
    passed(invoke('prepare'))
    passed(invoke('attest'))
    const ledgerPath = join(root, 'ledger')
    const state = JSON.parse(readFileSync(ledgerPath, 'utf8'))
    state.count = 6
    writeFileSync(ledgerPath, JSON.stringify(state))
    failed(invoke('holder'))
    failed(invoke('cleanup'))
    assert.equal(JSON.parse(readFileSync(ledgerPath, 'utf8')).count, 7)
    assert.equal(passed(invoke('offline-cleanup')).cleanup, true)
  })
})

test('endpoint refuses native CLI before configuration/fixture access and emits only safe booleans/status', () => {
  const endpoint = fileURLToPath(new URL('../diagnostics/web-worker/endpoint.php', import.meta.url))
  const result = spawnSync('php', ['-d','display_errors=0','-d','log_errors=0',endpoint], { encoding: 'utf8' })
  assert.equal(result.status, 0)
  assert.equal(result.stderr, '')
  const data = JSON.parse(result.stdout)
  assert.equal(data.status, 'denied')
  assert.deepEqual(Object.keys(data), ['status',...flags])
  assert.ok(flags.every(name => data[name] === false))
})
