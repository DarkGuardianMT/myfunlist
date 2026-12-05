import test from 'node:test'
import assert from 'node:assert/strict'
import { readLegacyLibrary } from '../src/services/legacyLibrary.js'
import {
  importChunks, importLegacyItems, isImportCompleted, legacyCandidate,
  markImportCompleted, toImportItem,
} from '../src/services/legacyImport.js'
import { clearCsrfToken } from '../src/services/apiClient.js'
import { currentUser } from '../src/composables/authState.js'
import { checkLegacyImport, resetImportPrompt, useLegacyImport } from '../src/composables/useLegacyImport.js'
import { resetLibrary, useLibrary } from '../src/composables/useLibrary.js'

const book = { source: 'google-books', mediaType: 'book', sourceId: 'b1',
  title: 'Local title', authors: ['Author'] }
const localItem = (version = 2, addedAt = '2026-01-01T01:02:03.000Z') => ({
  media: version === 1 ? { ...book, mediaType: undefined } : book,
  userMedia: { mediaKey: version === 1 ? 'google-books:b1' : 'google-books:book:b1',
    status: 'reading', rating: 7.5, addedAt },
})

function storage(entries = []) {
  const values = new Map(entries)
  globalThis.window = { localStorage: {
    getItem: (key) => values.get(key) ?? null,
    setItem: (key, value) => values.set(key, value),
    removeItem: (key) => values.delete(key),
  } }
  return values
}

test('v2, v1, and Trackora data remain readable without writes', () => {
  for (const [key, version] of [
    ['myfunlist_library', 2], ['myfunlist_library', 1], ['trackora_library', 1],
  ]) {
    const raw = JSON.stringify({ version, items: [localItem(version)] })
    const values = storage([[key, raw]])
    const [entry] = readLegacyLibrary()
    assert.equal(entry.userMedia.mediaKey, 'google-books:book:b1')
    assert.equal(entry.userMedia.rating, 7.5)
    assert.equal(values.get(key), raw)
    assert.equal(legacyCandidate().length, 1)
  }
})

test('import payload omits local metadata and replaces only known epoch placeholder', () => {
  const stamp = '2026-09-27T12:00:00.000Z'
  const converted = toImportItem(localItem(2, '1970-01-01T00:00:00.000Z'), stamp)
  assert.deepEqual(converted, { media: {
    source: 'google-books', mediaType: 'book', sourceId: 'b1',
  }, userMedia: { status: 'reading', rating: 7.5, addedAt: stamp } })
  assert.equal(toImportItem(localItem(), stamp).userMedia.addedAt, '2026-01-01T01:02:03.000Z')
})

test('a large collection is chunked and completed flag leaves browser data intact', async () => {
  clearCsrfToken()
  const items = Array.from({ length: 215 }, (_, index) => ({
    ...localItem(), media: { ...book, sourceId: `b${index}` },
  }))
  const values = storage([['myfunlist_library', JSON.stringify({ version: 2, items: [localItem()] })]])
  assert.deepEqual(importChunks(items.map((entry) => toImportItem(entry, new Date().toISOString())))
    .map((chunk) => chunk.length), [50, 50, 50, 50, 15])
  const sizes = []
  globalThis.fetch = async (path, options) => {
    if (path.endsWith('/csrf')) return { ok: true, status: 200,
      json: async () => ({ data: { csrfToken: 'csrf' } }) }
    const payload = JSON.parse(options.body)
    sizes.push(payload.items.length)
    assert.ok(payload.items.every((entry) => Object.keys(entry.media).length === 3))
    return { ok: true, status: 200, json: async () => ({ data: {
      summary: { imported: payload.items.length, existing: 0, duplicate: 0, failed: 0 },
    } }) }
  }
  const result = await importLegacyItems(items)
  assert.deepEqual(sizes, [50, 50, 50, 50, 15])
  assert.equal(result.summary.imported, 215)
  markImportCompleted('user-1', items)
  assert.equal(isImportCompleted('user-1', items), true)
  assert.equal(isImportCompleted('user-2', items), false)
  assert.ok(values.has('myfunlist_library'))
})

test('a failed later chunk keeps successful progress and local data', async () => {
  clearCsrfToken()
  const items = Array.from({ length: 201 }, (_, index) => ({
    ...localItem(), media: { ...book, sourceId: `b${index}` },
  }))
  const values = storage([['myfunlist_library', JSON.stringify({ version: 2, items: [localItem()] })]])
  let chunks = 0
  globalThis.fetch = async (path) => {
    if (path.endsWith('/csrf')) return { ok: true, status: 200,
      json: async () => ({ data: { csrfToken: 'csrf' } }) }
    chunks++
    if (chunks === 2) throw new Error('offline')
    return { ok: true, status: 200, json: async () => ({ data: {
      summary: { imported: 49, existing: 1, duplicate: 0, failed: 0 },
    } }) }
  }
  const result = await importLegacyItems(items)
  assert.equal(result.summary.imported, 49)
  assert.equal(result.summary.existing, 1)
  assert.equal(result.summary.pending, 151)
  assert.equal(result.error.code, 'network_error')
  assert.ok(values.has('myfunlist_library'))
})

test('completed import refetches account Library, marks completion, and leaves old data', async () => {
  clearCsrfToken()
  currentUser.value = { id: 'import-user', email: 'import@example.test' }
  resetLibrary()
  const values = storage([['myfunlist_library', JSON.stringify({ version: 2, items: [localItem()] })]])
  let loaded = []
  let libraryGets = 0
  globalThis.fetch = async (path) => {
    if (path.endsWith('/csrf')) return { ok: true, status: 200,
      json: async () => ({ data: { csrfToken: 'csrf' } }) }
    if (path.endsWith('/import')) {
      loaded = [{ media: book, userMedia: { id: '7', mediaKey: 'google-books:book:b1',
        status: 'reading', rating: 7.5, addedAt: '2026-01-01T01:02:03.000Z' } }]
      return { ok: true, status: 200, json: async () => ({ data: {
        summary: { imported: 1, existing: 0, duplicate: 0, failed: 0 },
      } }) }
    }
    libraryGets++
    return { ok: true, status: 200, json: async () => ({ data: loaded }) }
  }
  checkLegacyImport()
  const offer = useLegacyImport()
  assert.equal(offer.offerVisible.value, true)
  await offer.startImport()
  assert.equal(offer.offerVisible.value, false)
  assert.equal(offer.importSummary.value.imported, 1)
  assert.equal(libraryGets, 1)
  assert.equal(useLibrary().libraryItems.value[0].media.title, 'Local title')
  assert.ok(values.has('myfunlist_library'))
  checkLegacyImport()
  assert.equal(offer.offerVisible.value, false)
  currentUser.value = null
  resetLibrary()
})

test('partial import failure stays retryable and does not set completion flag', async () => {
  clearCsrfToken()
  currentUser.value = { id: 'partial-user', email: 'partial@example.test' }
  resetLibrary()
  const values = storage([['myfunlist_library', JSON.stringify({ version: 2, items: [localItem()] })]])
  globalThis.fetch = async (path) => {
    if (path.endsWith('/csrf')) return { ok: true, status: 200,
      json: async () => ({ data: { csrfToken: 'csrf' } }) }
    if (path.endsWith('/import')) return { ok: true, status: 200,
      json: async () => ({ data: { summary: { imported: 0, existing: 0, duplicate: 0, failed: 1 } } }) }
    return { ok: true, status: 200, json: async () => ({ data: [] }) }
  }
  checkLegacyImport()
  const offer = useLegacyImport()
  await offer.startImport()
  assert.equal(offer.offerVisible.value, true)
  assert.equal(offer.importSummary.value.failed, 1)
  assert.equal(isImportCompleted('partial-user', legacyCandidate()), false)
  assert.ok(values.has('myfunlist_library'))
  offer.dismissImport()
  assert.equal(offer.offerVisible.value, false)
  assert.equal(offer.importSummary.value, null)
  assert.equal(offer.importError.value, '')
  checkLegacyImport()
  assert.equal(offer.offerVisible.value, false)
  currentUser.value = null
  resetLibrary()
})

test('rate-limited import pauses with retry feedback and keeps browser data', async () => {
  clearCsrfToken()
  currentUser.value = { id: 'limited-user', email: 'limited@example.test' }
  resetLibrary()
  const values = storage([['myfunlist_library', JSON.stringify({ version: 2, items: [localItem()] })]])
  globalThis.fetch = async (path) => {
    if (path.endsWith('/csrf')) return { ok: true, status: 200,
      json: async () => ({ data: { csrfToken: 'csrf' } }) }
    if (path.endsWith('/import')) return { ok: false, status: 429,
      json: async () => ({ error: { code: 'rate_limited', message: 'Too many requests. Please try again later.' } }) }
    return { ok: true, status: 200, json: async () => ({ data: [] }) }
  }
  checkLegacyImport()
  const offer = useLegacyImport()
  await offer.startImport()
  assert.match(offer.importError.value, /Too many import requests/)
  assert.equal(offer.importSummary.value.pending, 1)
  assert.equal(isImportCompleted('limited-user', legacyCandidate()), false)
  assert.ok(values.has('myfunlist_library'))
  currentUser.value = null
  resetLibrary()
})

test('late import result from another account cannot show a prompt or mark completion', async () => {
  clearCsrfToken()
  currentUser.value = { id: 'old-user', email: 'old@example.test' }
  resetLibrary()
  storage([['myfunlist_library', JSON.stringify({ version: 2, items: [localItem()] })]])
  let releaseImport
  let signalStarted
  const importStarted = new Promise((resolve) => { signalStarted = resolve })
  globalThis.fetch = async (path) => {
    if (path.endsWith('/csrf')) return { ok: true, status: 200,
      json: async () => ({ data: { csrfToken: 'csrf' } }) }
    if (path.endsWith('/import')) return new Promise((resolve) => {
      releaseImport = resolve
      signalStarted()
    })
    return { ok: true, status: 200, json: async () => ({ data: [] }) }
  }
  checkLegacyImport()
  const offer = useLegacyImport()
  const pending = offer.startImport()
  await importStarted
  currentUser.value = { id: 'new-user', email: 'new@example.test' }
  resetLibrary()
  resetImportPrompt()
  releaseImport({ ok: true, status: 200, json: async () => ({ data: {
    summary: { imported: 1, existing: 0, duplicate: 0, failed: 0 },
  } }) })
  await pending
  assert.equal(offer.importSummary.value, null)
  assert.equal(offer.offerVisible.value, false)
  assert.equal(offer.isImporting.value, false)
  assert.equal(isImportCompleted('old-user', legacyCandidate()), false)
  currentUser.value = null
  resetLibrary()
})

test('a committed first batch cannot continue after logout and another login', async () => {
  const { useAuth } = await import('../src/composables/useAuth.js')
  const auth = useAuth()
  clearCsrfToken()
  currentUser.value = { id: 'account-a' }
  let serverAccount = 'account-a'
  const items = Array.from({ length: 201 }, (_, index) => ({
    ...localItem(), media: { ...book, sourceId: `isolation-${index}` },
    userMedia: { ...localItem().userMedia, mediaKey: `google-books:book:isolation-${index}` },
  }))
  const raw = JSON.stringify({ version: 2, items })
  const values = storage([['myfunlist_library', raw]])
  const committed = []
  const firstBatch = Promise.withResolvers()
  const firstBody = Promise.withResolvers()
  const response = (data) => ({ ok: true, status: 200, json: async () => ({ data }) })
  globalThis.fetch = async (path, options) => {
    if (path.endsWith('/csrf')) return response({ csrfToken: `token-${serverAccount}` })
    if (path.endsWith('/logout')) {
      serverAccount = null
      return { ok: true, status: 204 }
    }
    if (path.endsWith('/login')) {
      serverAccount = JSON.parse(options.body).email
      return response({ user: { id: serverAccount } })
    }
    if (!path.endsWith('/import')) return response([])
    assert.equal(options.headers['X-Account-Id'], serverAccount)
    const count = JSON.parse(options.body).items.length
    committed.push([serverAccount, count])
    if (committed.length === 1) {
      firstBatch.resolve(options.signal)
      return { ok: true, status: 200, json: () => firstBody.promise }
    }
    return response({ summary: { imported: committed.length === 2 ? 0 : count,
      existing: committed.length === 2 ? count : 0, duplicate: 0, failed: 0 } })
  }
  checkLegacyImport()
  const offer = useLegacyImport()
  const oldImport = offer.startImport()
  const signal = await firstBatch.promise
  await auth.logout()
  await auth.login('account-b', 'password')
  firstBody.resolve({ data: { summary: { imported: 50, existing: 0, duplicate: 0, failed: 0 } } })
  await oldImport
  assert.deepEqual(committed, [['account-a', 50]])
  assert.equal(signal.aborted, true)
  assert.equal(offer.importSummary.value, null)
  assert.equal(offer.importError.value, '')
  await auth.logout()
  await auth.login('account-a', 'password')
  assert.deepEqual(committed, [['account-a', 50]])
  assert.match(offer.importError.value, /interrupted/i)
  assert.equal(isImportCompleted('account-a', legacyCandidate()), false)
  await offer.startImport()
  assert.deepEqual(committed, [['account-a', 50], ['account-a', 50], ['account-a', 50],
    ['account-a', 50], ['account-a', 50], ['account-a', 1]])
  assert.equal(offer.importSummary.value.existing, 50)
  assert.equal(offer.importSummary.value.imported, 151)
  assert.equal(isImportCompleted('account-a', legacyCandidate()), true)
  assert.equal(values.get('myfunlist_library'), raw)
  await auth.logout()
})

test('session expiration during import stops before any further batch', { timeout: 5000 }, async () => {
  const { useAuth } = await import('../src/composables/useAuth.js')
  const auth = useAuth()
  clearCsrfToken()
  currentUser.value = { id: 'expired-import' }
  const items = Array.from({ length: 401 }, (_, index) => ({
    media: { ...book, sourceId: `expired-${index}` },
    userMedia: { ...localItem().userMedia, mediaKey: `google-books:book:expired-${index}` },
  }))
  const raw = JSON.stringify({ version: 2, items })
  const values = storage([['myfunlist_library', raw]])
  let batches = 0
  globalThis.fetch = async (path) => {
    if (path.endsWith('/csrf')) return { ok: true, status: 200, json: async () => ({ data: { csrfToken: 'csrf' } }) }
    if (path.endsWith('/login')) return { ok: true, status: 200, json: async () => ({ data: { user: { id: 'expired-import' } } }) }
    if (path.endsWith('/logout')) return { ok: true, status: 204 }
    if (path.endsWith('/import')) {
      if (++batches === 1) return { ok: true, status: 200, json: async () => ({ data: { summary: { imported: 50, existing: 0, duplicate: 0, failed: 0 } } }) }
      return { ok: false, status: 401, json: async () => ({ error: { code: 'unauthenticated' } }) }
    }
    return { ok: true, status: 200, json: async () => ({ data: [] }) }
  }
  checkLegacyImport()
  const offer = useLegacyImport()
  await offer.startImport()
  assert.equal(auth.currentUser.value, null)
  assert.match(auth.authError.value, /session ended/)
  assert.equal(batches, 2)
  assert.equal(offer.importSummary.value, null)
  await auth.login('member@example.test', 'password')
  assert.match(offer.importError.value, /interrupted/i)
  assert.equal(batches, 2)
  assert.equal(values.get('myfunlist_library'), raw)
  await auth.logout()
})

test('automatic throttling retries stop after six waits without progress', async t => {
  t.mock.timers.enable({ apis: ['setTimeout', 'Date'] })
  clearCsrfToken()
  let calls = 0
  globalThis.fetch = async path => path.endsWith('/csrf')
    ? { ok: true, status: 200, json: async () => ({ data: { csrfToken: 'csrf' } }) }
    : { ok: false, status: 429, headers: new Headers({ 'Retry-After': '2' }),
      json: async () => { calls++; return { error: { code: 'provider_capacity' } } } }
  const snapshots = []
  const resultPromise = importLegacyItems([localItem()], { onProgress: state => snapshots.push(state) })
  for (let i = 0; i < 7; i++) {
    await new Promise(resolve => setImmediate(resolve))
    t.mock.timers.tick(2500)
  }
  const result = await resultPromise
  assert.equal(calls, 7)
  assert.equal(result.error.code, 'provider_capacity')
  assert.equal(result.summary.pending, 1)
  assert.equal(snapshots.filter(state => state.waitUntil).length, 6)
})
