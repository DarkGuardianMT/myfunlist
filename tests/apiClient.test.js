import test from 'node:test'
import assert from 'node:assert/strict'
import { advanceAuthEpoch, clearCsrfToken, request, setAccountIdSource, setSessionExpiredHandler } from '../src/services/apiClient.js'
import { requestPasswordReset, resetPassword } from '../src/services/accountRecovery.js'
import { completeSignup, requestSignup } from '../src/services/signup.js'

const response = (payload, status = 200) => ({
  status, ok: status >= 200 && status < 300, json: async () => payload,
})
const token = csrfToken => response({ data: { csrfToken } })
const rejectedCsrf = () => response({ error: { code: 'invalid_csrf', message: 'Invalid CSRF token.' } }, 403)

test('unwraps data and sends same-origin credentials with CSRF on mutations', async () => {
  clearCsrfToken()
  const calls = []
  globalThis.fetch = async (path, options) => {
    calls.push({ path, options })
    return path.endsWith('/csrf')
      ? response({ data: { csrfToken: 'test-token' } })
      : response({ data: { saved: true } })
  }
  assert.deepEqual(await request('/api/v1/library'), { saved: true })
  assert.deepEqual(await request('/api/v1/library', { method: 'POST', body: { value: 1 } }), { saved: true })
  assert.equal(calls.length, 3)
  assert.ok(calls.every((call) => call.options.credentials === 'same-origin'))
  assert.equal(calls[2].options.headers['X-CSRF-Token'], 'test-token')
})

test('one account value is captured before CSRF, with an explicit override for delegated work', async t => {
  clearCsrfToken()
  let account = '101'
  setAccountIdSource(() => account)
  t.after(() => { setAccountIdSource(null); clearCsrfToken() })
  const pending = Promise.withResolvers()
  const calls = []
  globalThis.fetch = async (path, options) => {
    calls.push([path, new Headers(options.headers)])
    return path.endsWith('/csrf') ? pending.promise : response({ data: [] })
  }
  const write = request('/api/v1/lists', { method: 'POST', headers: { 'X-Account-ID': 'duplicate' } })
  account = '202'
  pending.resolve(token('fixture-token'))
  await write
  await request('/api/v1/library')
  await request('/api/v1/discover/game', { handleUnauthorized: false, accountId: '101' })
  await request('/api/v1/shared/lists', { handleUnauthorized: false, credentials: 'omit', headers: { 'x-account-id': '101' } })
  await requestSignup('reader@example.test')
  await completeSignup('proof', 'fixture-password')
  await requestPasswordReset('reader@example.test')
  await resetPassword('proof', 'fixture-password', 'fixture-password')
  assert.deepEqual(calls.map(([path, headers]) => [path, headers.get('X-Account-Id')]), [
    ['/api/v1/auth/csrf', null], ['/api/v1/lists', '101'], ['/api/v1/library', '202'],
    ['/api/v1/discover/game', '101'], ['/api/v1/shared/lists', null],
    ['/api/v1/auth/register/request', null], ['/api/v1/auth/register/complete', null],
    ['/api/v1/auth/recovery/request', null], ['/api/v1/auth/recovery/reset', null],
  ])
})

test('concurrent CSRF failures refresh on manual retry only and keep the replacement token', async t => {
  clearCsrfToken()
  t.after(clearCsrfToken)
  setAccountIdSource(() => '101')
  t.after(() => setAccountIdSource(null))
  const delayedFailure = Promise.withResolvers()
  const refresh = Promise.withResolvers()
  const calls = []
  let tokenReads = 0
  let writes = 0
  globalThis.fetch = async (path, { headers }) => {
    calls.push([path, headers['X-CSRF-Token']])
    if (path.endsWith('/csrf')) return ++tokenReads === 1 ? token('old-token') : refresh.promise
    writes++
    if (writes === 1) return rejectedCsrf()
    if (writes === 2) return delayedFailure.promise
    return response({ data: { saved: true } })
  }
  const submit = () => request('/api/v1/profile', { method: 'PATCH' })
  const first = assert.rejects(submit(), { code: 'invalid_csrf', message: 'Your session changed. Please try again.' })
  const delayed = assert.rejects(submit(), { code: 'invalid_csrf' })
  await first
  assert.equal(tokenReads, 1)
  assert.equal(writes, 2)
  const retry = submit()
  const anotherWrite = submit()
  assert.equal(tokenReads, 2)
  refresh.resolve(token('fresh-token'))
  await Promise.all([retry, anotherWrite])
  delayedFailure.resolve(rejectedCsrf())
  await delayed
  await submit()
  assert.deepEqual(calls.map(([, sent]) => sent), [undefined, 'old-token', 'old-token', undefined,
    'fresh-token', 'fresh-token', 'fresh-token'])
})

test('an account change discards delayed reads and stops writes waiting for a token', async t => {
  clearCsrfToken()
  setAccountIdSource(() => '101')
  t.after(() => { setAccountIdSource(null); clearCsrfToken() })
  const csrf = Promise.withResolvers()
  const profile = Promise.withResolvers()
  const calls = []
  globalThis.fetch = async (path, { method }) => {
    calls.push(`${method} ${path}`)
    return path.endsWith('/csrf') ? csrf.promise : profile.promise
  }
  const read = assert.rejects(request('/api/v1/profile'), { code: 'stale_request' })
  const write = assert.rejects(request('/api/v1/lists', { method: 'POST' }), { code: 'stale_request' })
  advanceAuthEpoch()
  clearCsrfToken()
  profile.resolve(response({ data: { user: { id: '101' } } }))
  csrf.resolve(token('expired-context-token'))
  await Promise.all([read, write])
  assert.deepEqual(calls, ['GET /api/v1/profile', 'GET /api/v1/auth/csrf'])
})

test('preserves structured errors and handles network and malformed responses', async () => {
  globalThis.fetch = async () => response({ error: {
    code: 'validation_error', message: 'Check the fields.', fields: { email: 'Invalid email.' },
  } }, 422)
  await assert.rejects(request('/api/v1/test'), { code: 'validation_error', status: 422,
    fields: { email: 'Invalid email.' } })
  globalThis.fetch = async () => { throw new Error('offline') }
  await assert.rejects(request('/api/v1/test'), { code: 'network_error' })
  globalThis.fetch = async () => ({ status: 502, ok: false, json: async () => { throw new Error('html') } })
  await assert.rejects(request('/api/v1/test'), { code: 'invalid_response' })
})

test('bounded discovery requests time out without changing authentication state', async () => {
  let expired = 0
  setSessionExpiredHandler(() => { expired++ })
  globalThis.fetch = async (_path, { signal }) => new Promise((_resolve, reject) => {
    signal.addEventListener('abort', () => reject(new Error('aborted')), { once: true })
  })
  await assert.rejects(request('/api/v1/discover/movie?q=matrix', {
    handleUnauthorized: false, timeoutMs: 5,
  }), { code: 'request_timeout', status: 0 })
  assert.equal(expired, 0)
  setSessionExpiredHandler(null)
})

test('a mutation whose context changes while awaiting CSRF is never sent', async () => {
  clearCsrfToken()
  let current = true
  let finish
  const calls = []
  globalThis.fetch = async (path) => {
    calls.push(path)
    return new Promise((resolve) => { finish = resolve })
  }
  const pending = request('/api/v1/lists/1/items', {
    method: 'POST', body: { userMediaId: '100' }, isCurrent: () => current,
  })
  current = false
  finish(response({ data: { csrfToken: 'fixture-csrf' } }))
  await assert.rejects(pending, { code: 'stale_request' })
  assert.deepEqual(calls, ['/api/v1/auth/csrf'])
  clearCsrfToken()
})
