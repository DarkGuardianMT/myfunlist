import test from 'node:test'
import assert from 'node:assert/strict'
import { useAuth } from '../src/composables/useAuth.js'
import { useLibrary } from '../src/composables/useLibrary.js'
import { useLists } from '../src/composables/useLists.js'
import { currentUser } from '../src/composables/authState.js'
import { clearCsrfToken } from '../src/services/apiClient.js'

const data = (value, status = 200) => ({ ok: status >= 200 && status < 300,
  status, json: async () => ({ data: value }) })
const error = (code, status, fields) => ({ ok: false, status, json: async () => ({
  error: { code, message: code, ...(fields ? { fields } : {}) },
}) })

test('startup accepts anonymous 401 and authenticated account', async () => {
  clearCsrfToken()
  let account = null
  globalThis.fetch = async (path) => {
    if (path.endsWith('/me')) return account ? data({ user: account }) : error('unauthenticated', 401)
    if (path.endsWith('/csrf')) return data({ csrfToken: 'csrf' })
    return data([])
  }
  const auth = useAuth()
  await auth.refreshCurrentUser()
  assert.equal(auth.currentUser.value, null)
  assert.equal(auth.authError.value, '')
  account = { id: '1', email: 'one@example.com' }
  await auth.refreshCurrentUser()
  assert.equal(auth.currentUser.value.email, account.email)
  await useLibrary().loadLibrary()
  assert.equal(useLibrary().isLibraryLoaded.value, true)
})

test('login errors preserve guest state and successful authentication rotates CSRF', async () => {
  clearCsrfToken()
  const calls = []
  let loginFailure = true
  globalThis.fetch = async (path, options) => {
    calls.push({ path, options })
    if (path.endsWith('/me')) return error('unauthenticated', 401)
    if (path.endsWith('/csrf')) return data({ csrfToken: `csrf-${calls.length}` })
    if (path.endsWith('/login')) return loginFailure
      ? error('invalid_credentials', 401)
      : data({ user: { id: '2', email: 'two@example.com' } })
    if (path.endsWith('/library')) return data([])
    if (path.endsWith('/lists')) return data([{ id: '10', title: 'Private list' }])
    if (path.endsWith('/logout')) return { status: 204, ok: true }
    throw new Error(path)
  }
  const auth = useAuth()
  await auth.refreshCurrentUser()
  await assert.rejects(auth.login('two@example.com', 'wrong'), { code: 'invalid_credentials' })
  assert.equal(auth.currentUser.value, null)
  loginFailure = false
  await auth.login('two@example.com', 'long-password')
  assert.equal(auth.currentUser.value.id, '2')
  await useLists().loadLists()
  assert.equal(useLists().lists.value.length, 1)
  await auth.logout()
  assert.notEqual(calls.findLast((call) => call.path.endsWith('/login')).options.headers['X-CSRF-Token'],
    calls.find((call) => call.path.endsWith('/logout')).options.headers['X-CSRF-Token'])
  assert.equal(auth.currentUser.value, null)
  assert.deepEqual(useLibrary().libraryItems.value, [])
  assert.deepEqual(useLists().lists.value, [])
  await auth.login('two@example.com', 'long-password')
  assert.equal(auth.currentUser.value.id, '2')
  globalThis.fetch = async () => error('unauthenticated', 401)
  await assert.rejects(useLibrary().loadLibrary(true))
  assert.equal(currentUser.value, null)
  assert.deepEqual(useLibrary().libraryItems.value, [])
})

test('unexpected mutation 401 clears a loaded account without retrying', async () => {
  clearCsrfToken()
  let unauthorizedCalls = 0
  const saved = { media: { source: 'rawg', mediaType: 'game', sourceId: '77', title: 'Game' },
    userMedia: { id: '7', mediaKey: 'rawg:game:77', status: 'playing', rating: 7.5,
      addedAt: '2026-01-01T00:00:00Z' } }
  globalThis.fetch = async (path, options) => {
    if (path.endsWith('/csrf')) return data({ csrfToken: 'csrf' })
    if (path.endsWith('/login')) return data({ user: { id: '7', email: 'seven@example.com' } })
    if (path === '/api/v1/library' && options.method === 'GET') return data([saved])
    unauthorizedCalls++
    return error('unauthenticated', 401)
  }
  const auth = useAuth()
  const library = useLibrary()
  await auth.login('seven@example.com', 'long-password')
  await library.loadLibrary()
  assert.equal(library.libraryItems.value.length, 1)
  await assert.rejects(library.updateLibraryRating('rawg:game:77', 8), { status: 401 })
  assert.equal(auth.currentUser.value, null)
  assert.deepEqual(library.libraryItems.value, [])
  assert.equal(library.isLibraryLoaded.value, false)
  assert.equal(unauthorizedCalls, 1)
})

test('a later Library 401 expires the authenticated session', async () => {
  clearCsrfToken()
  const pending = Promise.withResolvers()
  globalThis.fetch = async (path) => {
    if (path.endsWith('/csrf')) return data({ csrfToken: 'csrf' })
    if (path.endsWith('/login')) return data({ user: { id: '8', email: 'eight@example.com' } })
    return pending.promise
  }
  const auth = useAuth()
  await auth.login('eight@example.com', 'long-password')
  assert.equal(auth.currentUser.value.id, '8')
  const load = useLibrary().loadLibrary()
  pending.resolve(error('unauthenticated', 401))
  await assert.rejects(load, { status: 401 })
  assert.equal(auth.currentUser.value, null)
  assert.match(auth.authError.value, /Your session ended/)
  assert.deepEqual(useLibrary().libraryItems.value, [])
})

for (const flow of ['login', 'restore']) {
  test(`${flow} completes before a shared Library load and preserves the account on failure`, { timeout: 5000 }, async () => {
    clearCsrfToken()
    const pending = Promise.withResolvers()
    const user = { id: flow }
    let reads = 0
    globalThis.fetch = async (path, { headers }) => {
      if (path.endsWith('/csrf')) return data({ csrfToken: 'csrf' })
      if (path.endsWith('/login') || path.endsWith('/me')) return data({ user })
      if (path.endsWith('/logout')) return { status: 204, ok: true }
      assert.equal(headers['X-Account-Id'], flow)
      return ++reads === 1 ? pending.promise : data([])
    }
    const auth = useAuth()
    const library = useLibrary()
    if (flow === 'login') await auth.login('member@example.test', 'long-password')
    else await auth.refreshCurrentUser()
    assert.equal(auth.currentUser.value.id, flow)
    assert.equal(auth.isAuthLoading.value, false)
    assert.equal(library.isLibraryLoading.value, true)
    const first = library.loadLibrary()
    const second = library.loadLibrary()
    pending.resolve(error('unavailable', 503))
    for (const load of [first, second]) await assert.rejects(load, { status: 503 })
    assert.equal(reads, 1)
    assert.equal(library.isLibraryLoaded.value, false)
    assert.equal(library.libraryError.value, 'unavailable')
    assert.equal(auth.currentUser.value.id, flow)
    await library.loadLibrary()
    assert.equal(reads, 2)
    assert.equal(library.isLibraryLoaded.value, true)
    assert.deepEqual(library.libraryItems.value, [])
    await auth.logout()
  })
}

test('profile updates ignore a mismatched user and logout 401 clears only the local account', async () => {
  const auth = useAuth()
  const user = { id: '101', displayName: 'First account' }
  const other = { id: '202', displayName: 'Second account' }
  const calls = []
  globalThis.fetch = async (path, { headers }) => {
    calls.push([path, headers['X-Account-Id']])
    if (path.endsWith('/me')) return data({ user })
    if (path.endsWith('/csrf')) return data({ csrfToken: 'fixture-token' })
    if (path.endsWith('/profile')) return data({ user: other })
    if (path.endsWith('/logout')) return error('unauthenticated', 401)
    return data([])
  }
  await auth.refreshCurrentUser()
  await useLibrary().loadLibrary()
  await assert.rejects(auth.updateProfile({ displayName: 'Draft name' }), { code: 'invalid_response' })
  assert.deepEqual(auth.currentUser.value, user)
  await auth.logout()
  assert.equal(auth.currentUser.value, null)
  assert.equal(auth.authError.value, '')
  assert.deepEqual(calls, [['/api/v1/auth/me', undefined], ['/api/v1/library', '101'],
    ['/api/v1/auth/csrf', undefined], ['/api/v1/profile', '101'], ['/api/v1/auth/logout', '101']])
})

test('a known account binds session refresh and refuses to adopt a different account', async () => {
  const auth = useAuth()
  let server = { id: '101' }
  const accounts = []
  globalThis.fetch = async (path, { headers }) => {
    if (!path.endsWith('/me')) return data([])
    accounts.push(headers['X-Account-Id'])
    return data({ user: server })
  }
  await auth.refreshCurrentUser()
  await useLibrary().loadLibrary()
  server = { id: '202' }
  await auth.refreshCurrentUser()
  assert.equal(auth.currentUser.value, null)
  assert.deepEqual(accounts, [undefined, '101'])
})
