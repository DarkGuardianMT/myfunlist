import assert from 'node:assert/strict'
import { execFileSync, spawn, spawnSync } from 'node:child_process'
import { once } from 'node:events'
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { connect, createServer } from 'node:net'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import test from 'node:test'
import { setTimeout as delay } from 'node:timers/promises'
import { configurePreflightSsh } from '../scripts/diagnostics/configure-preflight-ssh.mjs'

test('pinned staging configuration rejects a different SSH host key before authentication', { timeout: 10000 }, async (context) => {
  const directory = mkdtempSync(join(tmpdir(), 'myfunlist-sshd-'))
  let daemon
  context.after(async () => {
    if (daemon?.pid && daemon.exitCode === null && daemon.signalCode === null) {
      daemon.kill()
      await once(daemon, 'close')
    }
    rmSync(directory, { recursive: true, force: true })
  })
  function key(name) {
    const path = join(directory, name)
    execFileSync('ssh-keygen', ['-q', '-t', 'ed25519', '-N', '', '-f', path])
    return path
  }
  const serverKey = key('actual')
  const pinnedKey = key('pinned')
  const clientKey = key('client')
  const reservation = createServer().listen(0, '127.0.0.1')
  await once(reservation, 'listening')
  const { port } = reservation.address()
  await new Promise(resolve => reservation.close(resolve))
  const config = join(directory, 'sshd.conf')
  writeFileSync(config, [
    `Port ${port}`, 'ListenAddress 127.0.0.1', `HostKey ${serverKey}`,
    `PidFile ${join(directory, 'sshd.pid')}`, 'UsePAM no', 'PasswordAuthentication no',
  ].join('\n') + '\n')
  daemon = spawn('/usr/sbin/sshd', ['-D', '-e', '-f', config], { stdio: ['ignore', 'ignore', 'pipe'] })
  let diagnostic = ''
  daemon.stderr.setEncoding('utf8').on('data', chunk => { diagnostic += chunk })
  let ready = false
  for (let attempt = 0; attempt < 40 && daemon.exitCode === null; attempt++) {
    ready = await new Promise(resolve => {
      const socket = connect({ port, host: '127.0.0.1' })
      socket.once('connect', () => { socket.destroy(); resolve(true) })
      socket.once('error', () => resolve(false))
    })
    if (ready) break
    await delay(50)
  }
  assert.ok(ready, diagnostic)
  const publicPin = readFileSync(pinnedKey + '.pub', 'utf8').trim().split(' ').slice(0, 2).join(' ')
  configurePreflightSsh({
    RUNNER_TEMP: directory, STAGING_HOST: '127.0.0.1', STAGING_PORT: String(port), STAGING_USER: 'fixture',
    STAGING_SSH_KEY: readFileSync(clientKey, 'utf8'), STAGING_SSH_HOST_KEY: publicPin,
  })
  const result = spawnSync('ssh', ['-F', join(directory, 'staging-preflight/config'), 'staging', 'true'], {
    encoding: 'utf8', timeout: 5000,
  })
  assert.equal(result.status, 255, result.stderr)
  assert.match(result.stderr, /Host key verification failed/)
  assert.match(result.stderr, /REMOTE HOST IDENTIFICATION HAS CHANGED/)
})
