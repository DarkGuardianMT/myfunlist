import test from 'node:test'
import assert from 'node:assert/strict'
import { effectScope } from 'vue'
import { currentUser, isAuthLoading } from '../src/composables/authState.js'
import { useMediaDetails } from '../src/composables/useMediaDetails.js'
import { getMediaDetailPath, getMediaKey } from '../src/domain/mediaIdentity.js'
import { possibleGameMatches } from '../src/domain/gameDuplicates.js'
import { discoverResultId } from '../src/router/authReturn.js'
import { importLegacyItems } from '../src/services/legacyImport.js'
import { readLegacyLibrary } from '../src/services/legacyLibrary.js'
import { addItem } from '../src/services/libraryRepository.js'
import { fetchMediaDetail } from '../src/services/mediaDetails.js'
import { searchGames, searchIgdbGames } from '../src/services/mediaDiscovery.js'
import { downloadTierListPng, renderTierListCover } from '../src/services/tierListPng.js'
import { ok, settle } from './support/mediaDetails.js'

const igdb = { source: 'igdb', sourceId: '51', mediaType: 'game' }
const rawg = { ...igdb, source: 'rawg' }
const artworkImage = 'https://images.igdb.com/igdb/image/upload/t_cover_big/co_1-Ab.jpg'
const port = { ...igdb, title: 'Quake', artworkImage, details: { gameType: 'Port',
  versionTitle: 'Handheld', parentGameId: '52', parentGameTitle: 'Quake' } }

test('IGDB IDs, source, variant and artwork are exact and isolated from default Games search', async () => {
  assert.notEqual(getMediaKey(rawg), getMediaKey(igdb))
  assert.equal(getMediaDetailPath(igdb), '/media/game/igdb/51')
  assert.equal(getMediaDetailPath({ ...igdb, mediaType: 'movie' }), null)
  for (const sourceId of ['0', '01', '-1', 42, '2147483648', '1\n']) assert.equal(getMediaDetailPath({ ...igdb, sourceId }), null)
  assert.equal(discoverResultId(igdb), 'result-igdb.51')
  assert.equal(discoverResultId(rawg), 'result-51')
  assert.equal(discoverResultId(igdb, undefined, true), undefined)
  await assert.rejects(searchGames('Quake', { requestImpl: async path => {
    assert.equal(path, '/api/v1/discover/game?q=Quake')
    return [{ ...port, platforms: ['PC'] }]
  } }), { code: 'invalid_response' })
  const fetch = data => fetchMediaDetail(igdb, { accountId: '7', requestImpl: async (path, options) => {
    assert.equal(path, '/api/v1/media/game/igdb/51')
    assert.equal(options.headers['X-Account-Id'], '7')
    assert.equal(options.cache, 'no-store')
    return data
  } })
  assert.deepEqual(await fetch(port), port)
  const large = { ...port, artworkImage: artworkImage.replace('cover_big/', 'cover_big_2x/') }
  assert.deepEqual(await fetch(large), large)
  for (const invalid of [{ source: 'rawg' }, { sourceId: '52' }, { details: { parentGameId: '01' } },
    { backdropImage: artworkImage }, { artworkImage: artworkImage + '?tag=1' },
    { artworkImage: artworkImage.replace('igdb.com', 'igdb.com.example.test') },
    { artworkImage: artworkImage.replace('co_1-Ab', '../path') }, { artworkImage: artworkImage + '\n' }]) {
    await assert.rejects(fetch({ ...port, ...invalid }), { code: 'invalid_response' })
  }
})

test('explicit IGDB search binds the session and preserves same-title exact variants', async () => {
  const first = { ...igdb, title: 'Quake', platforms: ['PC'], coverImage: artworkImage }
  const second = { ...first, sourceId: '52', gameType: 'Port', coverImage: null }
  const options = { accountId: '7', requestImpl: async (path, request) => {
    assert.equal(path, '/api/v1/discover/game?q=Quake&provider=igdb')
    assert.equal(request.headers['X-Account-Id'], '7')
    assert.equal(request.cache, 'no-store')
    return [first, second]
  } }
  assert.deepEqual(await searchIgdbGames(' Quake ', options), [first, second])
  await assert.rejects(searchIgdbGames('Quake'), { code: 'not_found' })
  for (const bad of [{ source: 'rawg' }, { sourceId: '051' }, { coverImage: 'https://example.test/cover.jpg' }]) {
    await assert.rejects(searchIgdbGames('Quake', { ...options, requestImpl: async () => [{ ...first, ...bad }] }),
      { code: 'invalid_response' })
  }
})

test('possible duplicates use supplied Library entries and preserve edition words and known year/platform', () => {
  const selected = { ...igdb, title: ' Quake ', details: { releaseDate: '1996-06-22', platforms: ['PC (Microsoft Windows)'] } }
  const candidate = { ...rawg, title: 'QUAKE', releaseYear: '1996', platforms: ['PC'] }
  const entry = { media: candidate }
  const alternatives = [{ title: 'Quake II' }, { title: 'Quake Remastered' }, { releaseYear: '1997' },
    { releaseYear: null }, { platforms: ['Nintendo Switch'] }, { platforms: [] }, { source: 'igdb' }]
  assert.deepEqual(possibleGameMatches(selected, [entry, ...alternatives.map(fields => ({ media: { ...candidate, ...fields } }))]), [entry])
  assert.deepEqual(possibleGameMatches(candidate, [{ media: selected }]), [{ media: selected }])
  assert.deepEqual(possibleGameMatches(selected, []), [])
})

test('IGDB detail neither shares the public cache nor survives account changes', async t => {
  const scope = effectScope()
  const original = globalThis.fetch
  t.after(() => {
    scope.stop()
    currentUser.value = null
    isAuthLoading.value = true
    globalThis.fetch = original
  })
  let calls = 0
  globalThis.fetch = async () => {
    calls++
    return ok({ ...port, savedSummary: true, title: 'Saved by ' + currentUser.value.id })
  }
  const page = scope.run(() => useMediaDetails(igdb))
  isAuthLoading.value = false
  assert.equal(calls, 0)
  currentUser.value = { id: '1' }
  await settle()
  assert.equal(page.detail.value.title, 'Saved by 1')
  currentUser.value = { id: '2' }
  assert.equal(page.detail.value, null)
  await settle()
  assert.equal(page.detail.value.title, 'Saved by 2')
  currentUser.value = null
  assert.equal(page.detail.value, null)
  assert.equal(calls, 2)
})

test('legacy imports and unbound Library additions cannot introduce IGDB', async t => {
  const original = globalThis.fetch
  t.after(() => { delete globalThis.window; globalThis.fetch = original })
  let calls = 0
  globalThis.fetch = async () => { calls++ }
  const items = [igdb, rawg].map(media => ({ media, userMedia: { mediaKey: getMediaKey(media) } }))
  globalThis.window = { localStorage: { getItem: () => JSON.stringify({ version: 2, items }) } }
  assert.deepEqual(readLegacyLibrary().map(item => item.media.source), ['rawg'])
  await assert.rejects(importLegacyItems(items), /IGDB/)
  await assert.rejects(addItem(igdb), /Invalid media/)
  assert.equal(calls, 0)
})

test('both PNG paths redact IGDB titles, initials, years and images before loading and painting', async t => {
  const urls = []
  const labels = []
  const context = new Proxy({
    fillText: text => labels.push(text),
    measureText: text => ({ width: text.length }),
  }, { get: (target, key) => target[key] ?? (() => {}) })
  const canvas = { getContext: () => context, toBlob: done => done(new Blob(['png'])) }
  const link = { click() {}, remove() {} }
  globalThis.document = { createElement: name => name === 'canvas' ? canvas : link, body: { append() {} } }
  globalThis.getComputedStyle = () => ({ getPropertyValue: () => '#fff' })
  globalThis.Image = class {
    set src(url) { urls.push(url); this.onload() }
  }
  t.after(() => { delete globalThis.Image; delete globalThis.getComputedStyle; delete globalThis.document })
  const board = { title: 'Fixture', unranked: [], tiers: [{ id: 's', name: 'S', color: 'Lime', items: [
    { ...port, year: 1996 }, { source: 'custom', title: 'Other', mediaType: 'game', artworkImage },
    { ...rawg, title: 'Example', artworkImage: 'https://example.test/allowed.jpg' },
  ] }] }
  const signal = new AbortController().signal
  await downloadTierListPng(board, { querySelectorAll: () => [] }, signal)
  assert.ok(labels.includes('Game'))
  assert.ok(labels.includes('Example'))
  assert.doesNotMatch(labels.join(' '), /Quake|Port|1996|Handheld/)
  assert.deepEqual(urls, ['https://example.test/allowed.jpg'])
  labels.length = urls.length = 0
  await renderTierListCover(board, signal)
  assert.ok(labels.includes('GA'))
  assert.ok(labels.includes('EX'))
  assert.ok(!labels.includes('QU'))
  assert.deepEqual(urls, ['https://example.test/allowed.jpg'])
})
