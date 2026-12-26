import test, { beforeEach, afterEach } from 'node:test'
import assert from 'node:assert/strict'
import { clearOpenLibraryCache, forgetOpenLibraryEdition, forgetOpenLibrarySearch, getOpenLibraryCooldown, normalizeOpenLibraryOptions, searchOpenLibrary, openLibraryError, validIsbn } from '../src/services/openLibrary.js'
import { resolveBookProvider } from '../src/domain/bookProviders.js'
import { getMediaDetailRoute } from '../src/domain/mediaIdentity.js'
import { advanceAuthEpoch } from '../src/services/apiClient.js'

const originalFetch = globalThis.fetch
const work = { provider: 'open-library', workId: 'OL1W', workTitle: 'A modern book', authors: [],
  firstPublicationYear: 2024, editionCount: 2, cover: null,
  selectedEdition: { editionId: 'OL2M', title: 'Een modern boek', languages: ['dut'], languageStatus: 'match',
    publicationDates: ['2025-03'], isbns: ['9780261103344'] } }
const result = (items = [work]) => ({ provider: 'open-library', items, providerTotal: items.length,
  omitted: { invalid: 0, duplicateWork: 0, language: 0, isbn: 0 } })
const ok = (data) => ({ ok: true, json: async () => ({ data }) })
beforeEach(clearOpenLibraryCache)
afterEach(() => { globalThis.fetch = originalFetch })

test('the enabled frontend defaults to Open Library; explicit providers remain isolated', () => {
  assert.equal(resolveBookProvider(undefined, false), 'google-books')
  assert.equal(resolveBookProvider(undefined, true), 'open-library')
  assert.equal(resolveBookProvider('google-books', true), 'google-books')
  assert.equal(resolveBookProvider('open-library', false), 'open-library')
  assert.equal(resolveBookProvider(['google-books'], false), 'google-books')
  assert.deepEqual(getMediaDetailRoute({ source: 'open-library', mediaType: 'book', sourceId: 'OL2M' }), {
    name: 'media-detail', params: { source: 'open-library', mediaType: 'book', sourceId: 'OL2M' },
  })
  assert.equal(getMediaDetailRoute({ source: 'open-library', mediaType: 'book', sourceId: 'OL2W' }), null)
})

test('forgetting one local Open Library search preserves other queries, filter variants and shared cooldown', async () => {
  let calls = 0
  globalThis.fetch = async () => { calls++; return ok(result()) }
  await searchOpenLibrary('shared')
  await searchOpenLibrary('other')
  await searchOpenLibrary('shared', { language: 'nl' })
  forgetOpenLibrarySearch('shared')
  await searchOpenLibrary('other')
  await searchOpenLibrary('shared', { language: 'nl' })
  assert.equal(calls, 3)
  await searchOpenLibrary('shared')
  assert.equal(calls, 4)
  globalThis.fetch = async () => { calls++; return { ok: false, status: 429, headers: new Headers({ 'Retry-After': '90' }), json: async () => ({ error: { code: 'rate_limited' } }) } }
  await assert.rejects(searchOpenLibrary('limited'))
  const cooldown = getOpenLibraryCooldown()
  forgetOpenLibrarySearch('limited')
  assert.equal(getOpenLibraryCooldown(), cooldown)
  await assert.rejects(searchOpenLibrary('shared'))
  assert.equal(calls, 5)
})

test('forgetting a pending Open Library query cannot suppress its provider-protecting cooldown', async () => {
  let finish
  globalThis.fetch = () => new Promise(resolve => { finish = resolve })
  const pending = searchOpenLibrary('pending')
  forgetOpenLibrarySearch('pending')
  finish({ ok: false, status: 503, headers: new Headers({ 'Retry-After': '60' }), json: async () => ({ error: { code: 'provider_unavailable' } }) })
  await assert.rejects(pending)
  assert.ok(getOpenLibraryCooldown())
})

test('default Open Library searches share cached and pending results only within the current session', async () => {
  let release
  let calls = 0
  globalThis.fetch = () => {
    calls++
    if (calls === 1) return new Promise(resolve => { release = resolve })
    return Promise.resolve(ok(result([])))
  }
  const first = searchOpenLibrary('shared')
  const duplicate = searchOpenLibrary('shared')
  assert.equal(calls, 1)
  advanceAuthEpoch()
  assert.deepEqual((await searchOpenLibrary('shared')).items, [])
  release(ok(result()))
  assert.deepEqual((await first).items, [work])
  assert.deepEqual((await duplicate).items, [work])
  assert.deepEqual((await searchOpenLibrary('shared')).items, [])
  assert.equal(calls, 2)
})

test('discarding rejected Edition snapshots does not bypass an existing provider cooldown', async () => {
  let calls = 0
  globalThis.fetch = async () => {
    calls++
    return calls === 1 ? ok(result()) : { ok: false, status: 429, json: async () => ({ error: { code: 'rate_limited' } }) }
  }
  await searchOpenLibrary('cached')
  await assert.rejects(searchOpenLibrary('limited'), { status: 429 })
  forgetOpenLibraryEdition('OL2M')
  await assert.rejects(searchOpenLibrary('cached'), { status: 429 })
  assert.equal(calls, 2)
})

test('explicit renewal bypasses only the matching client cache and deduplicates pending requests', async () => {
  let calls = 0
  let finish
  globalThis.fetch = async () => { calls++; return ok(result()) }
  await searchOpenLibrary('retained')
  await searchOpenLibrary('other')
  await searchOpenLibrary('retained', { language: 'nl' })
  globalThis.fetch = () => { calls++; return new Promise(resolve => { finish = resolve }) }
  const first = searchOpenLibrary('retained', {}, { refresh: true })
  const duplicate = searchOpenLibrary('retained', {}, { refresh: true })
  const ordinary = searchOpenLibrary('retained')
  assert.equal(calls, 4)
  await searchOpenLibrary('other')
  await searchOpenLibrary('retained', { language: 'nl' })
  assert.equal(calls, 4)
  finish(ok(result([{ ...work, selectedEdition: { ...work.selectedEdition, editionId: 'OL3M' } }])))
  for (const data of await Promise.all([first, duplicate, ordinary])) assert.equal(data.items[0].selectedEdition.editionId, 'OL3M')
  assert.equal((await searchOpenLibrary('retained')).items[0].selectedEdition.editionId, 'OL3M')
  assert.equal(calls, 4)
})

test('explicit renewal cannot bypass a cooldown and does not clear unrelated cached results', async t => {
  let now = 1000000
  t.mock.method(Date, 'now', () => now)
  let calls = 0
  globalThis.fetch = async () => { calls++; return ok(result()) }
  await searchOpenLibrary('other')
  globalThis.fetch = async () => { calls++; return { ok: false, status: 503, headers: new Headers({ 'Retry-After': '90' }), json: async () => ({ error: { code: 'provider_busy' } }) } }
  await assert.rejects(searchOpenLibrary('retained', {}, { refresh: true }))
  await assert.rejects(searchOpenLibrary('other', {}, { refresh: true }))
  assert.equal(calls, 2)
  now += 90000
  await searchOpenLibrary('other')
  assert.equal(calls, 2)
})

test('all search fields use one same-origin pilot request; language modes are explicit', async () => {
  for (const field of ['general', 'title', 'author', 'isbn']) {
    for (const language of ['any', 'en', 'nl', 'tr']) {
      const q = field === 'isbn' ? '978-0-261-10334-4' : 'İstanbul & modern books'
      globalThis.fetch = async (path, options) => {
        assert.ok(path.startsWith('/api/v1/pilot/open-library/search?'))
        const params = new URL(path, 'http://localhost').searchParams
        assert.equal(params.get('q'), field === 'isbn' ? '9780261103344' : q)
        assert.equal(params.get('field'), field)
        assert.equal(params.get('language'), language === 'any' ? null : language)
        assert.equal(params.get('languageMode'), language === 'any' ? 'preferred' : 'strict')
        assert.equal(params.get('limit'), '10')
        assert.equal(options.method, 'GET')
        assert.equal(options.body, undefined)
        return ok(result([{ ...work, selectedEdition: { ...work.selectedEdition,
          languages: [{ en: 'eng', nl: 'dut', tr: 'tur', any: 'dut' }[language]] } }]))
      }
      const response = await searchOpenLibrary(q, { field, language, languageMode: 'strict' })
      assert.equal(response.items[0].workId, 'OL1W')
      assert.equal(response.items[0].selectedEdition.editionId, 'OL2M')
    }
  }
  assert.deepEqual(normalizeOpenLibraryOptions({ field: ['title'], language: 'de', languageMode: 'strict' }),
    { field: 'general', language: 'any', languageMode: 'preferred' })
})

test('ISBN validation rejects invalid checksums locally and accepts ISBN-10 X', async () => {
  globalThis.fetch = () => assert.fail('Invalid input must not use provider budget')
  for (const q of ['', '9780261103345', 'OL1W', '1234', 'a'.repeat(201), 'a\n']) {
    await assert.rejects(searchOpenLibrary(q, { field: 'isbn' }), error => error.status === 422)
  }
  assert.equal(validIsbn('0261103342'), true)
  assert.equal(validIsbn('080442957X'), true)
  assert.equal(validIsbn('9780261103344'), true)
})

test('empty successes cache, concurrent identical searches deduplicate, and filters isolate caches', async () => {
  let finish
  let calls = 0
  globalThis.fetch = () => { calls++; return new Promise(resolve => { finish = resolve }) }
  const first = searchOpenLibrary('none')
  const second = searchOpenLibrary('none')
  finish(ok(result([])))
  assert.deepEqual(await first, await second)
  await searchOpenLibrary('none')
  assert.equal(calls, 1)
  globalThis.fetch = async () => { calls++; return ok(result([])) }
  await searchOpenLibrary('none', { language: 'nl' })
  await searchOpenLibrary('none', { language: 'nl', languageMode: 'strict' })
  assert.equal(calls, 3)
})

test('invalid edition kinds, ISBNs, URLs, duplicated Works and malformed responses fail closed', async () => {
  for (const data of [{}, result([{ ...work, workId: 'OL2M' }]), result([work, work]),
    result([{ ...work, selectedEdition: { ...work.selectedEdition, editionId: 'OL1W' } }]),
    result([{ ...work, selectedEdition: { ...work.selectedEdition, isbns: ['9780261103345'] } }]),
    result([{ ...work, cover: { id: 1, url: 'https://evil.example/cover' } }])]) {
    globalThis.fetch = async () => ok(data)
    await assert.rejects(searchOpenLibrary('book'), error => error.code === 'invalid_response')
  }
  globalThis.fetch = async () => ok(result([{ ...work, selectedEdition: null }]))
  assert.equal((await searchOpenLibrary('book')).items[0].selectedEdition, null)
})

test('errors remain distinct, uncached, and never trigger fallback or automatic retries', async t => {
  t.mock.timers.enable({ apis: ['Date'], now: 1000000 })
  let calls = 0
  for (const [status, code, state, seconds = 2] of [[404, 'not_found', 'unavailable'], [422, 'validation_error', 'invalid'],
    [429, 'rate_limited', 'rate-limited'], [503, 'provider_busy', 'busy'], [503, 'provider_unavailable', 'unavailable', 60], [502, 'provider_error', 'error']]) {
    globalThis.fetch = async path => {
      calls++
      assert.ok(path.startsWith('/api/v1/pilot/open-library/search?'))
      return { ok: false, status, headers: new Headers({ 'Retry-After': String(seconds) }), json: async () => ({ error: { code } }) }
    }
    const before = calls
    for (let i = 0; i < 2; i++) {
      await assert.rejects(searchOpenLibrary('same query'), error => {
        assert.equal(error.retryAfter, seconds)
        assert.equal(error.status, status)
        assert.equal(error.code, code)
        return openLibraryError(error).state === state
      })
      t.mock.timers.tick(Math.max(code === 'provider_busy' ? 2 : 60, seconds) * 1000)
    }
    assert.equal(calls, before + 2)
  }
  globalThis.fetch = async () => { throw new Error('offline') }
  await assert.rejects(searchOpenLibrary('book'), error => openLibraryError(error).state === 'error')
})

test('strict language and ISBN responses must actually support the requested selection', async () => {
  globalThis.fetch = async () => ok(result())
  await assert.rejects(searchOpenLibrary('book', { language: 'en', languageMode: 'strict' }), error => error.code === 'invalid_response')
  await assert.rejects(searchOpenLibrary('0261103342', { field: 'isbn' }), error => error.code === 'invalid_response')
  globalThis.fetch = async () => ok(result([{ ...work, selectedEdition: { ...work.selectedEdition, languages: [] } }]))
  await assert.rejects(searchOpenLibrary('book', { language: 'nl', languageMode: 'strict' }), error => error.code === 'invalid_response')
})

test('cache expires after five minutes and evicts the oldest beyond twenty entries', async t => {
  t.mock.timers.enable({ apis: ['Date'], now: 1000000 })
  let calls = 0
  globalThis.fetch = async () => { calls++; return ok(result([])) }
  for (let i = 0; i <= 20; i++) await searchOpenLibrary(`book ${i}`)
  await searchOpenLibrary('book 20')
  assert.equal(calls, 21)
  await searchOpenLibrary('book 0')
  assert.equal(calls, 22)
  t.mock.timers.tick(300001)
  await searchOpenLibrary('book 20')
  assert.equal(calls, 23)
})

test('shared cooldown blocks changed queries and cached searches until the deadline', async t => {
  t.mock.timers.enable({ apis: ['Date'], now: 1000000 })
  let calls = 0
  globalThis.fetch = async () => { calls++; return ok(result([])) }
  await searchOpenLibrary('cached')
  globalThis.fetch = async () => {
    calls++
    return { ok: false, status: 503, headers: new Headers({ 'Retry-After': '5' }), json: async () => ({ error: { code: 'provider_busy' } }) }
  }
  await assert.rejects(searchOpenLibrary('busy'), error => error.code === 'provider_busy')
  for (const query of ['changed', 'cached']) {
    await assert.rejects(searchOpenLibrary(query), error => error.code === 'provider_busy')
  }
  assert.equal(calls, 2)
  t.mock.timers.tick(4999)
  await assert.rejects(searchOpenLibrary('changed'), error => error.code === 'provider_busy')
  t.mock.timers.tick(1)
  assert.equal(calls, 2)
  await searchOpenLibrary('cached')
  assert.equal(calls, 2)
  globalThis.fetch = async () => { calls++; return ok(result([])) }
  await searchOpenLibrary('busy')
  assert.equal(calls, 3)
})

test('clearing the cache rejects late cache writes and cooldowns from the previous generation', async () => {
  let finish
  let calls = 0
  globalThis.fetch = () => { calls++; return new Promise(resolve => { finish = resolve }) }
  const first = searchOpenLibrary('same')
  clearOpenLibraryCache()
  finish({ ok: false, status: 429, headers: new Headers({ 'Retry-After': '90' }), json: async () => ({ error: { code: 'rate_limited' } }) })
  await assert.rejects(first, error => error.status === 429)
  const second = searchOpenLibrary('same')
  clearOpenLibraryCache()
  finish(ok(result([])))
  await second
  globalThis.fetch = async () => { calls++; return ok(result()) }
  assert.equal((await searchOpenLibrary('same')).items.length, 1)
  assert.equal(calls, 3)
})
