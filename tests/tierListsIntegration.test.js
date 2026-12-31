import assert from 'node:assert/strict'
import test from 'node:test'
import { effectScope, ref, shallowRef } from 'vue'
import { addTier, moveMedia, removeMedia, removeTier } from '../prototypes/tier-lists/board.js'
import { useTierLists } from '../src/composables/useTierLists.js'
import { getMediaDetailRoute, getMediaKey } from '../src/domain/mediaIdentity.js'
import { customCover, tierMediaKey, validateCustomMedia } from '../src/domain/tierListCustomMedia.js'
import { boardContent, boardSave, decodeBoard, isBoardId, saveOutcome } from '../src/domain/tierLists.js'
import { ApiError, clearCsrfToken, request } from '../src/services/apiClient.js'
import { clearOpenLibraryCache, searchOpenLibrary } from '../src/services/openLibrary.js'
import { tierListRepository } from '../src/services/tierListRepository.js'

const time = '2026-11-22T12:34:56.123456Z'
const media = (source, mediaType, sourceId, title = 'Fixture') => ({ source, mediaType, sourceId, title, artworkImage: null })
const movie = media('tmdb', 'movie', '123')
const tv = media('tmdb', 'tv', '123')
const edition = media('open-library', 'book', 'OL123M', 'Exact Edition')
const novel = { ...media('custom', 'book', '57e31a84-5088-4fb4-b87d-20d811ddc45d', 'The Glass Orchard'),
  year: 2024, artworkImage: 'https://covers.example.test/orchard.png' }
const fixture = (changes = {}) => ({
  id: '9007199254740993', title: 'Original', description: null, allowedTypes: ['movie', 'tv', 'book', 'game'],
  revision: 1, createdAt: time, updatedAt: time, tiers: [
    { key: 's', name: 'S', color: 'Lime', items: [movie, tv] },
    { key: 'a', name: 'A', color: 'Amber', items: [] },
  ], unranked: [], ...changes,
})
const board = changes => decodeBoard(fixture(changes))
const summary = changes => ({ ...fixture(changes), itemCount: 2 })
const turn = () => new Promise(resolve => setImmediate(resolve))
const timeout = () => new ApiError('timeout', 0, 'request_timeout')
const conflict = () => new ApiError('conflict', 409, 'revision_conflict')

function deferred() {
  let resolve
  let reject
  const promise = new Promise((yes, no) => { resolve = yes; reject = no })
  return { promise, resolve, reject }
}

function workspace(t, api = {}, section = 'tier-lists-board') {
  const context = ref({ account: '10', section, id: fixture().id })
  const held = shallowRef(null)
  const ended = ref(false)
  const scope = effectScope()
  const state = scope.run(() => useTierLists(() => context.value, {
    api: { get: async () => board(), ...api }, attempt: shallowRef(null), held, ended,
    makeKey: () => 'fixed-uuid', now: () => 1000,
  }))
  function expire() {
    ended.value = true
    context.value = { ...context.value, account: null }
  }
  t.after(() => scope.stop())
  return { context, state, expire, held }
}

test('existing IGDB placements survive reordering, new placements require a saved key, and direct prepare stays blocked', async t => {
  const port = { ...media('igdb', 'game', '123', 'Quake'), gameType: 'Port', versionTitle: 'Console' }
  const original = media('rawg', 'game', '123', 'Quake')
  const saved = board({ unranked: [port, original] })
  assert.deepEqual(saved.unranked, [port, original])
  const draft = structuredClone(saved)
  draft.tiers[0].items.push(draft.unranked.shift())
  const payload = boardSave(draft, saved)
  assert.deepEqual(payload.tiers[0].items.at(-1), { source: 'igdb', mediaType: 'game', sourceId: '123' })
  assert.equal(payload.unranked[0].source, 'rawg')
  assert.throws(() => boardSave(draft, board()), /IGDB/)
  assert.throws(() => boardSave(draft, board(), new Set(['rawg:game:123'])), /IGDB/)
  assert.deepEqual(boardSave(draft, board(), new Set(['igdb:game:123'])).tiers[0].items.at(-1),
    { source: 'igdb', mediaType: 'game', sourceId: '123' })
  const { state } = workspace(t)
  await state.load()
  assert.equal(state.addToDraft(port), false)
  assert.equal(await state.prepare(port), false)
  const api = tierListRepository(() => assert.fail('Unexpected request'))
  await assert.rejects(api.prepare('1', port), /IGDB/)
})

test('board IDs stay within the unsigned string contract', () => {
  for (const id of ['1', '9007199254740993', '18446744073709551615']) assert.equal(isBoardId(id), true)
  for (const id of [1, '0', '01', '1\n', '1/2', '18446744073709551616']) assert.equal(isBoardId(id), false)
})

test('board responses reject malformed, duplicate, out-of-scope and untrusted media', () => {
  const data = fixture()
  assert.deepEqual(board().tiers.map(tier => tier.id), ['s', 'a'])
  assert.notEqual(getMediaKey(movie), getMediaKey(tv))
  const bad = [
    { id: Number(data.id) }, { revision: '1' }, { createdAt: 'yesterday' }, { allowedTypes: ['book'] },
    { allowedTypes: ['movie', 'movie'] }, { tiers: [] },
    { tiers: [...data.tiers, { ...data.tiers[0] }] }, { tiers: [{ ...data.tiers[0], key: 'unranked' }] },
    { tiers: [{ ...data.tiers[0], key: 's\n' }] }, { unranked: [movie] },
    { unranked: [{ ...edition, sourceId: 'OL123W' }] }, { unranked: [{ ...edition, artworkImage: 'http://example.test/a' }] },
    { unranked: [{ ...edition, artworkImage: 'https://private@example.test/a' }] }, { unranked: [{ ...edition, artworkImage: undefined }] },
    { unranked: Array.from({ length: 100 }, (_, i) => media('tmdb', 'movie', String(1000 + i))) },
  ]
  for (const changes of bad) assert.equal(board(changes), null, JSON.stringify(changes))
})

test('PUT uses only exact identities and preserves order and explicit removals from a dropped tier', () => {
  const saved = board()
  const draft = board()
  draft.title = ' Draft '
  assert.equal(removeTier(draft, 's'), true)
  assert.equal(addTier(draft, 'new-tier-1'), true)
  assert.equal(moveMedia(draft, getMediaKey(tv), 'new-tier-1', 0), true)
  assert.equal(removeMedia(draft, getMediaKey(movie)), true)
  draft.unranked.push(edition)
  assert.deepEqual(boardSave(draft, saved), {
    title: 'Draft', description: null, allowedTypes: saved.allowedTypes, revision: 1,
    tiers: [
      { key: 'a', name: 'A', color: 'Amber', items: [] },
      { key: 'new-tier-1', name: 'New tier', color: 'Slate', items: [{ source: 'tmdb', mediaType: 'tv', sourceId: '123' }] },
    ],
    unranked: [{ source: 'open-library', mediaType: 'book', sourceId: 'OL123M' }],
    removedItems: [{ source: 'tmdb', mediaType: 'movie', sourceId: '123' }],
  })
  draft.allowedTypes = ['game']
  assert.throws(() => boardContent(draft), /allowed media types/)
})

test('custom media accepts web novels as books and validates every field before preview or Save', () => {
  const fields = { ...novel, title: '  The Glass Orchard  ', year: '2024' }
  const { sourceId, ...metadata } = novel
  assert.deepEqual(validateCustomMedia(fields, ['book']), { errors: {}, media: metadata })
  const invalid = validateCustomMedia({ ...fields, title: ' ', year: '2e3', artworkImage: 'https://user@covers.example.test/a' }, ['tv'])
  assert.deepEqual(Object.keys(invalid.errors), ['title', 'mediaType', 'year', 'artworkImage'])
  for (const url of ['javascript:alert(1)', 'data:image/png;base64,a', '//example.test/a', 'http://example.test/a',
    'https://@example.test/a', 'https://127.0.0.1/a', 'https://[::1]/a', 'https://service.local/a',
    'https://example.test:8443/a', 'https://example.test:/a', 'https://example.test:0443/a',
    'https://example.test\\@other.test/a', 'https://example.test/%zz']) {
    assert.equal(customCover(url), null, url)
  }
  assert.equal(customCover('HTTPS://covers.example.test:443/a'), 'HTTPS://covers.example.test:443/a')
  assert.equal(getMediaDetailRoute(novel), null)
  assert.equal(decodeBoard(fixture({ unranked: [{ ...novel, year: 10000 }] })), null)
  assert.equal(decodeBoard(fixture({ unranked: [{ ...novel, mediaType: { toString: null } }] })), null)
  assert.equal(decodeBoard(fixture({ unranked: [novel, { ...novel, mediaType: 'tv' }] })), null)
})

test('custom fields are part of save reconciliation, and removed tier references use the stable UUID', () => {
  const tiers = fixture().tiers
  tiers[0].items.push(novel)
  const saved = board({ tiers })
  const draft = board({ tiers })
  assert.equal(removeTier(draft, 's'), true)
  draft.unranked[2] = { ...novel, mediaType: 'tv', year: 2025, artworkImage: null }
  const payload = boardSave(draft, saved)
  assert.deepEqual(payload.unranked, [
    { source: movie.source, mediaType: movie.mediaType, sourceId: movie.sourceId },
    { source: tv.source, mediaType: tv.mediaType, sourceId: tv.sourceId },
    draft.unranked[2],
  ])
  assert.equal(payload.removedItems, undefined)
  assert.equal(saveOutcome({ ...draft, revision: 2 }, saved, payload), 'saved')
  assert.equal(saveOutcome({ ...draft, revision: 2, unranked: [movie, tv, { ...draft.unranked[2], year: 2024 }] }, saved, payload), 'conflict')
  assert.equal(saveOutcome({ ...draft, revision: 2, unranked: [movie, tv, { ...draft.unranked[2], artworkImage: novel.artworkImage }] }, saved, payload), 'conflict')
  assert.equal(removeMedia(draft, tierMediaKey(novel)), true)
  assert.deepEqual(boardSave(draft, saved).removedItems, [{ source: 'custom', mediaType: 'book', sourceId: novel.sourceId }])
})

test('the custom draft stays local until Save, and its metadata is cleared on account change', async t => {
  const { context, state } = workspace(t, { get: async () => board() })
  await turn()
  assert.equal(state.addCustom(novel), true)
  const [custom] = state.draft.value.unranked
  assert.notEqual(custom.sourceId, novel.sourceId)
  assert.equal(state.saved.value.unranked.length, 0)
  assert.equal(state.dirty.value, true)
  assert.equal(state.editCustom({ ...custom, title: 'The Glass Orchard Adaptation', mediaType: 'tv', artworkImage: null }), true)
  assert.equal(state.draft.value.unranked[0].sourceId, custom.sourceId)
  assert.equal(state.draft.value.unranked[0].mediaType, 'tv')
  context.value = { ...context.value, account: '20' }
  await turn()
  assert.equal(state.dirty.value, false)
  assert.equal(state.draft.value.unranked.length, 0)
  assert.equal(state.editCustom(custom), false)
})

test('repository validates cursor monotonicity, response identities and all request shapes', async () => {
  const calls = []
  let result
  const api = tierListRepository(async (path, options) => { calls.push([path, options]); return result })
  const id = fixture().id
  result = { boards: [summary()], nextCursor: id }
  assert.equal((await api.list(null)).nextCursor, id)
  result = { boards: [summary({ id: '42' })], nextCursor: null }
  assert.equal((await api.list(id)).boards[0].id, '42')
  assert.equal(calls.at(-1)[0], '/api/v1/tier-lists?beforeId=' + id)
  result = { boards: [summary(), summary()], nextCursor: id }
  await assert.rejects(api.list(null), { code: 'invalid_response' })
  result = fixture()
  const current = () => true
  const settings = { title: 'Original', description: null, allowedTypes: result.allowedTypes }
  await api.create(settings, 'retry-same', current)
  assert.deepEqual(calls.at(-1), ['/api/v1/tier-lists', { timeoutMs: 12000, method: 'POST', body: settings, idempotencyKey: 'retry-same', isCurrent: current }])
  await api.get(id, current)
  assert.equal(calls.at(-1)[0], '/api/v1/tier-lists/' + id)
  assert.throws(() => api.get('1\n'), /Invalid tier list ID/)
  result = fixture({ id: '42' })
  await assert.rejects(api.get(id), { code: 'invalid_response' })
  result = fixture({ revision: 2 })
  await api.save(id, { revision: 1 }, current)
  assert.equal(calls.at(-1)[1].method, 'PUT')
  result = null
  await api.remove(id, 2, current)
  assert.deepEqual(calls.at(-1)[1].body, { revision: 2 })
  result = edition
  assert.deepEqual(await api.prepare(id, edition, current), edition)
  assert.deepEqual(calls.at(-1), ['/api/v1/tier-lists/' + id + '/media/prepare', {
    timeoutMs: 12000, method: 'POST', body: { source: 'open-library', mediaType: 'book', sourceId: 'OL123M' }, isCurrent: current,
  }])
  result = { ...edition, sourceId: 'OL456M' }
  await assert.rejects(api.prepare(id, edition), { code: 'invalid_response' })
  await assert.rejects(api.prepare(id, { ...edition, sourceId: 'OL123W' }), /exact media identity/)
})

test('the shared client sends idempotency with CSRF and preserves Retry-After', async t => {
  clearCsrfToken()
  const fetch = globalThis.fetch
  const requests = []
  globalThis.fetch = async (path, options) => {
    requests.push([path, options])
    return path.endsWith('/csrf') ? Response.json({ data: { csrfToken: 'synthetic' } })
      : Response.json({ error: { code: 'rate_limited' } }, { status: 429, headers: { 'Retry-After': '11' } })
  }
  t.after(() => { globalThis.fetch = fetch; clearCsrfToken() })
  await assert.rejects(request('/api/v1/tier-lists', { method: 'POST', body: {}, idempotencyKey: 'reuse-this' }),
    error => error.code === 'rate_limited' && error.retryAfter === 11)
  assert.equal(requests[1][1].headers['Idempotency-Key'], 'reuse-this')
  assert.equal(requests[1][1].headers['X-CSRF-Token'], 'synthetic')
  assert.equal(requests[1][1].credentials, 'same-origin')
})

test('isolated Open Library selections recheck authorization instead of reusing another session’s result', async t => {
  clearOpenLibraryCache()
  const fetch = globalThis.fetch
  const data = { provider: 'open-library', providerTotal: 0, items: [],
    omitted: { invalid: 0, duplicateWork: 0, language: 0, isbn: 0 } }
  t.after(() => { globalThis.fetch = fetch; clearOpenLibraryCache() })
  let requests = 0
  globalThis.fetch = async () => ++requests === 1 ? Response.json({ data })
    : Response.json({ error: { code: 'forbidden' } }, { status: 403 })
  assert.deepEqual(await searchOpenLibrary('Synthetic'), data)
  assert.deepEqual(await searchOpenLibrary('Synthetic'), data)
  assert.equal(requests, 1)
  await assert.rejects(searchOpenLibrary('Synthetic', {}, { reuse: false }), { status: 403 })
  assert.equal(requests, 2)
})

test('the overview loads, pages and drops a stale response on account change', async t => {
  const oldPage = deferred()
  const calls = []
  const { state, context } = workspace(t, {
    async list(cursor) {
      calls.push(cursor)
      if (calls.length === 1) return { boards: [summary()], nextCursor: fixture().id }
      if (calls.length === 2) return oldPage.promise
      return { boards: [], nextCursor: null }
    },
  }, 'tier-lists')
  await turn()
  assert.equal(state.boards.value.length, 1)
  const more = state.load(true)
  assert.equal(state.loading.value, true)
  context.value = { ...context.value, account: '20' }
  oldPage.resolve({ boards: [summary({ id: '42' })], nextCursor: null })
  await more
  await turn()
  assert.deepEqual(calls, [null, fixture().id, null])
  assert.deepEqual(state.boards.value, [])
  assert.equal(state.loading.value, false)
})

test('uncertain creation retries the same payload and idempotency key', async t => {
  const first = deferred()
  const calls = []
  const { state } = workspace(t, {
    create(body, key) {
      calls.push({ body, key })
      return calls.length === 1 ? first.promise : Promise.resolve(board())
    },
  }, 'tier-lists-create')
  const fields = { title: ' Initial ', description: '', allowedTypes: ['game', 'movie'] }
  const creating = state.create(fields)
  assert.equal(await state.create(fields), null)
  first.reject(timeout())
  assert.equal(await creating, null)
  assert.match(state.createError.value, /could not be confirmed/)
  assert.equal((await state.create({ ...fields, title: 'Changed' })).id, fixture().id)
  assert.deepEqual(calls, Array(2).fill({ body: { title: 'Initial', description: null, allowedTypes: ['movie', 'game'] }, key: 'fixed-uuid' }))
  assert.equal(state.pendingCreation.value, null)
})

test('Library modifies only the draft; explicit preparation is scoped, serialized and rate-limited', async t => {
  const pending = deferred()
  const calls = []
  const { state } = workspace(t, { prepare: async (_id, item) => { calls.push(item); return pending.promise } })
  await turn()
  assert.equal(state.addToDraft(media('google-books', 'book', 'CaseSensitive')), true)
  assert.equal(state.addToDraft(media('google-books', 'book', 'CaseSensitive')), false)
  assert.deepEqual(calls, [])
  const prepare = state.prepare(edition)
  assert.equal(await state.prepare(edition), false)
  assert.equal(state.draft.value.unranked.length, 1)
  const limited = new ApiError('limited', 429, 'rate_limited')
  limited.retryAfter = 11
  pending.reject(limited)
  await assert.rejects(prepare, { code: 'rate_limited' })
  assert.equal(state.prepareCooldownUntil.value, 12000)
  assert.equal(await state.prepare(edition), false)
  assert.equal(state.saved.value.unranked.length, 0)
})

test('a prepared response is ignored after the picker closes or board changes', async t => {
  const pending = deferred()
  let open = true
  const { context, state } = workspace(t, { prepare: () => pending.promise })
  await turn()
  const prepare = state.prepare(edition, () => open)
  open = false
  context.value = { ...context.value, id: '42' }
  pending.resolve(edition)
  assert.equal(await prepare, false)
  assert.deepEqual(state.draft.value.unranked, [])
})

test('successful Save accepts the authoritative revision and blocks duplicate clicks', async t => {
  const pending = deferred()
  let calls = 0
  const { state } = workspace(t, { save: () => { calls++; return pending.promise } })
  await turn()
  state.draft.value.title = 'New'
  const save = state.save()
  await state.save()
  assert.equal(calls, 1)
  pending.resolve(board({ revision: 2, title: 'New' }))
  await save
  assert.equal(state.saved.value.revision, 2)
  assert.equal(state.dirty.value, false)
})

test('timeout reconciles an exactly matching write without issuing another PUT', async t => {
  let writes = 0
  let reads = 0
  const { state } = workspace(t, {
    get: async () => reads++ ? board({ title: 'New', revision: 2 }) : board(),
    save: async () => { writes++; throw timeout() },
  })
  await turn()
  state.draft.value.title = 'New'
  await state.save()
  assert.equal(writes, 1)
  assert.equal(reads, 2)
  assert.equal(state.savedMessage.value, 'Save confirmed')
  assert.equal(state.dirty.value, false)
})

test('unchanged and unconfirmed writes keep the draft and require a manual action', async t => {
  let checks = 0
  let writes = 0
  const { state } = workspace(t, {
    get: async () => { if (checks++ === 1) throw timeout(); return board() },
    save: async () => { writes++; throw timeout() },
  })
  await turn()
  state.draft.value.title = 'Unsent'
  await state.save()
  await state.save()
  assert.equal(writes, 1)
  assert.equal(state.verifyNeeded.value, true)
  await state.verifySave()
  assert.equal(state.verifyNeeded.value, false)
  assert.match(state.saveError.value, /previous revision/)
  assert.equal(state.draft.value.title, 'Unsent')
  assert.equal(state.dirty.value, true)
})

test('revision conflicts preserve the draft until an explicit reload, and unknown media is recoverable', async t => {
  let calls = 0
  let reads = 0
  const { state } = workspace(t, {
    get: async () => reads++ ? board({ revision: 3, title: 'Remote' }) : board(),
    save: async () => { if (calls++ === 0) throw new ApiError('private', 422, 'unknown_media'); throw conflict() },
  })
  await turn()
  state.draft.value.title = 'Draft'
  await state.save()
  assert.match(state.saveError.value, /unavailable in the catalogue/)
  assert.equal(state.dirty.value, true)
  await state.save()
  assert.equal(state.draft.value.title, 'Draft')
  assert.equal(state.conflictFound.value, true)
  await state.save()
  assert.equal(calls, 2)
  state.reloadLatest()
  assert.equal(state.draft.value.title, 'Remote')
  assert.equal(state.dirty.value, false)
})

test('a late save and session expiry never repopulate private state', async t => {
  const pending = deferred()
  let latest = board()
  let writes = 0
  const { state, context, expire, held } = workspace(t, {
    get: async () => latest, save: () => { writes++; return pending.promise },
  })
  await turn()
  state.draft.value.title = 'Old account draft'
  const save = state.save()
  expire()
  latest = board({ revision: 2, title: 'Old account draft' })
  pending.resolve(latest)
  await save
  assert.equal(state.draft.value, null)
  assert.equal(state.saved.value, null)
  assert.equal(state.dirty.value, false)
  assert.equal(state.saving.value, false)
  assert.equal(state.recoveryBoardId.value, undefined)
  assert.equal(held.value.account, '10')
  assert.equal(held.value.saved.revision, 1)

  context.value = { ...context.value, account: '10' }
  await turn()
  assert.equal(state.saved.value, latest)
  assert.equal(state.savedMessage.value, 'Save confirmed')
  assert.equal(state.dirty.value, false)
  assert.equal(state.hasHeldDraft.value, false)
  assert.equal(writes, 1)
})

test('draft recovery waits for a fresh read and retains the draft through navigation and transient errors', async t => {
  const pendingRead = deferred()
  const boardId = fixture().id
  let read = 0
  const { state, context, expire } = workspace(t, {
    get: async id => {
      if (id !== boardId) return board({ id, title: 'Other board' })
      if (read++ === 1) return pendingRead.promise
      if (read === 3) throw timeout()
      return board({ coverId: 'a'.repeat(32) })
    },
    save: () => assert.fail('Recovery must not write'),
  })
  await turn()
  state.draft.value.title = 'Private draft'
  expire()
  context.value = { ...context.value, account: '10' }
  assert.equal(state.draft.value, null)
  context.value = { ...context.value, id: '42' }
  pendingRead.resolve(board())
  await turn()
  assert.equal(state.draft.value.title, 'Other board')
  assert.equal(state.hasHeldDraft.value, true)

  context.value = { ...context.value, id: boardId }
  await turn()
  assert.equal(state.draft.value, null)
  assert.match(state.loadError.value, /timed out/)
  assert.equal(state.hasHeldDraft.value, true)
  await state.load()
  assert.equal(state.draft.value.title, 'Private draft')
  assert.equal(state.draft.value.coverId, 'a'.repeat(32))
  assert.equal(state.dirty.value, true)
  assert.equal(state.hasHeldDraft.value, false)
})

test('a newer server revision opens the comparison flow without permitting a save', async t => {
  let latest = board()
  const { state, context, expire } = workspace(t, {
    get: async () => latest, save: () => assert.fail('Recovery must not overwrite a newer board'),
  })
  await turn()
  state.draft.value.title = ''
  expire()
  latest = board({ revision: 2, title: 'Server revision' })
  context.value = { ...context.value, account: '10' }
  await turn()
  assert.equal(state.draft.value.title, '')
  assert.equal(state.saved.value.revision, 1)
  assert.equal(state.remote.value, latest)
  assert.equal(state.conflictFound.value, true)
  await state.save()
  state.reloadLatest()
  assert.equal(state.draft.value.title, 'Server revision')
  assert.equal(state.dirty.value, false)
})

test('another board is read-only and creation is blocked until the held draft is resolved', async t => {
  const originalId = fixture().id
  const { state, context, expire, held } = workspace(t, {
    get: async id => id === originalId ? board() : board({ id, title: 'Other board' }),
    create: () => assert.fail('Creation must wait for the held draft'),
    save: () => assert.fail('Save must wait for the held draft'),
    remove: () => assert.fail('Delete must wait for the held draft'),
    prepare: () => assert.fail('Preparation must wait for the held draft'),
  })
  await turn()
  state.draft.value.title = 'First draft'
  expire()
  const snapshot = held.value
  context.value = { account: '10', section: 'tier-lists-board', id: '42' }
  await turn()
  assert.equal(state.draft.value.title, 'Other board')
  assert.equal(state.recoveryBlocksEditing.value, true)
  assert.equal(state.addToDraft(edition), false)
  assert.equal(await state.prepare(edition), false)
  assert.equal(await state.deleteBoard(), false)
  // Verifieer ook de bewaakte Save en de bezette geheugenplek bij een onverwachte lokale wijziging.
  state.draft.value.title = 'Unexpected local change'
  await state.save()
  expire()
  assert.equal(held.value, snapshot)
  context.value = { account: '10', section: 'tier-lists-create' }
  assert.equal(await state.create({ title: 'New board' }), null)
  context.value = { account: '10', section: 'tier-lists-board', id: originalId }
  await turn()
  assert.equal(state.draft.value.title, 'First draft')
  assert.equal(state.recoveryBlocksEditing.value, false)
  assert.equal(held.value, null)
  expire()
  context.value = { account: '10', section: 'tier-lists-board', id: '42' }
  await turn()
  assert.equal(state.recoveryBlocksEditing.value, true)
  state.discardRecovery()
  assert.equal(held.value, null)
  assert.equal(state.recoveryBlocksEditing.value, false)
  assert.equal(state.addToDraft(edition), true)
})

test('a 401 during the recovery read leaves the same hidden draft for the next sign-in', async t => {
  let reads = 0
  const { state, context, expire, held } = workspace(t, {
    get: async () => {
      if (++reads === 2) {
        expire()
        throw new ApiError('Unauthenticated', 401)
      }
      return board()
    },
  })
  await turn()
  state.draft.value.title = 'Private draft'
  expire()
  const snapshot = held.value
  context.value = { ...context.value, account: '10' }
  await turn()
  assert.equal(context.value.account, null)
  assert.equal(held.value, snapshot)
  assert.equal(state.recoveryBoardId.value, undefined)
  assert.equal(state.draft.value, null)
  context.value = { ...context.value, account: '10' }
  await turn()
  assert.equal(state.draft.value.title, 'Private draft')
  assert.equal(held.value, null)
})

for (const status of [403, 404]) {
  test(`a held draft stays hidden for a board returning ${status} and can be discarded`, async t => {
    let accessible = true
    const { state, context, expire } = workspace(t, {
      get: async () => {
        if (!accessible) throw new ApiError('Unavailable', status)
        return board()
      },
    })
    await turn()
    state.draft.value.title = 'Private draft'
    expire()
    accessible = false
    context.value = { ...context.value, account: '10' }
    await turn()
    assert.equal(state.draft.value, null)
    assert.equal(state.unavailable.value, true)
    assert.equal(state.hasHeldDraft.value, true)
    state.discardRecovery()
    assert.equal(state.hasHeldDraft.value, false)
  })
}

test('leaving an account without session expiry does not hold the dirty editor', async t => {
  const { state, context } = workspace(t)
  await turn()
  state.draft.value.title = 'Private draft'
  context.value = { ...context.value, account: null }
  assert.equal(state.draft.value, null)
  assert.equal(state.hasHeldDraft.value, false)
})

test('reconciliation distinguishes unrelated revisions and permits ordered exact recovery', () => {
  const original = board()
  const submitted = boardSave({ ...original, title: 'Expected' }, original)
  assert.equal(saveOutcome(board({ revision: 2, title: 'Expected' }), original, submitted), 'saved')
  assert.equal(saveOutcome(board({ revision: 3, title: 'Expected' }), original, submitted), 'conflict')
  assert.equal(saveOutcome(board({ revision: 2, title: 'Other' }), original, submitted), 'conflict')
  assert.equal(saveOutcome(original, original, submitted), 'unchanged')
})
