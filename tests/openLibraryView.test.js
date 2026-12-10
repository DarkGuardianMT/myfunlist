import test, { after, afterEach, beforeEach } from 'node:test'
import assert from 'node:assert/strict'
import { JSDOM } from 'jsdom'
import { loadVueComponent } from './support/vueComponent.js'
const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'http://localhost/' })
for (const name of ['window', 'document', 'history', 'Document', 'ShadowRoot', 'HTMLElement', 'SVGElement', 'Element', 'Node', 'Event']) {
  globalThis[name] = name === 'window' ? dom.window : dom.window[name]
}
const { mount, flushPromises } = await import('@vue/test-utils')
const { createRouter, createMemoryHistory } = await import('vue-router')
const { clearOpenLibraryCache } = await import('../src/services/openLibrary.js')
const { clearDiscoverCache } = await import('../src/composables/useDiscoverSearch.js')
const { currentUser, isAuthLoading } = await import('../src/composables/authState.js')
const { setSessionExpiredHandler } = await import('../src/services/apiClient.js')
const { clearCsrfToken } = await import('../src/services/apiClient.js')
const { resetLibrary, useLibrary } = await import('../src/composables/useLibrary.js')
const OpenLibraryDiscover = await loadVueComponent(new URL('../src/components/OpenLibraryDiscover.vue', import.meta.url))
OpenLibraryDiscover.name = 'OpenLibraryDiscover'
const DiscoverView = await loadVueComponent(new URL('../src/views/DiscoverView.vue', import.meta.url))
const WorkCard = await loadVueComponent(new URL('../src/components/OpenLibraryWorkCard.vue', import.meta.url))
const LibraryAddButton = await loadVueComponent(new URL('../src/components/LibraryAddButton.vue', import.meta.url))
const originalFetch = globalThis.fetch
const mounted = []
const work = { provider: 'open-library', workId: 'OL1W', workTitle: 'A modern book', authors: [], firstPublicationYear: 2024,
  editionCount: 2, cover: null, provenance: {}, selectedEdition: { editionId: 'OL2M', title: 'Een modern boek',
    languages: ['dut'], languageStatus: 'match', publicationDates: ['2025-03'], isbns: [] } }
const response = (items = [work], omitted = {}) => ({ provider: 'open-library', items, providerTotal: items.length,
  omitted: { invalid: 0, duplicateWork: 0, language: 0, isbn: 0, ...omitted } })
const ok = data => ({ ok: true, json: async () => ({ data }) })
async function page(path = '/discover?provider=open-library&q=modern', component = OpenLibraryDiscover, props = { enabled: true }, stubs = {}) {
  const router = createRouter({ history: createMemoryHistory(), routes: [
    ...['/discover', '/library', '/login', '/register'].map(path => ({ path, component: {} })),
    { path: '/media/:mediaType/:source/:sourceId', name: 'media-detail', component: {} },
  ] })
  await router.push(path)
  const view = mount(component, { props, global: { plugins: [router], stubs } })
  mounted.push(view)
  await flushPromises()
  return { view, router }
}
beforeEach(() => {
  resetLibrary()
  clearCsrfToken()
  clearOpenLibraryCache()
  clearDiscoverCache()
  currentUser.value = null
  isAuthLoading.value = false
})
afterEach(() => { mounted.splice(0).forEach(view => view.unmount()); globalThis.fetch = originalFetch })
after(() => dom.window.close())

test('enabled discovery defaults to Open Library and preserves explicit Google selection', async () => {
  const calls = []
  globalThis.fetch = async path => {
    calls.push(path)
    if (path.startsWith('https://www.googleapis.com/')) return { ok: true, json: async () => ({ items: [{ id: 'volume1', volumeInfo: { title: 'Google volume' } }] }) }
    assert.ok(path.startsWith('/api/v1/pilot/open-library/search?'))
    return ok(response())
  }
  const { view } = await page('/discover?q=modern', DiscoverView, { openLibraryEnabled: true })
  assert.equal(view.get('#book-provider').element.value, 'open-library')
  assert.match(view.text(), /A modern book/)
  assert.equal(calls.length, 1)
  await view.get('#book-provider').setValue('google-books')
  await flushPromises()
  assert.match(view.text(), /Google volume/)
  await view.get('#book-provider').setValue('open-library')
  await flushPromises()
  assert.match(view.text(), /Edition-based book discovery/)
  assert.doesNotMatch(view.text(), /tester|pilot/i)
  assert.equal(currentUser.value, null)
  assert.equal(view.get('#book-provider option[value="open-library"]').text(), 'Open Library')
  assert.equal(calls.length, 2)
  await view.get('#book-provider').setValue('google-books')
  await flushPromises()
  assert.match(view.text(), /Google volume/)
  assert.equal(calls.length, 2)
})

for (const outcome of ['success', 'empty', 'error']) test(`Open Library restores ${outcome} display after API TTL without another request`, async t => {
  let now = Date.now()
  t.mock.method(Date, 'now', () => now)
  let calls = 0
  globalThis.fetch = async () => {
    calls++
    return outcome === 'error' ? { ok: false, status: 503, json: async () => ({ error: { code: 'provider_unavailable' } }) }
      : ok(response(outcome === 'empty' ? [] : [work]))
  }
  const first = await page()
  first.view.unmount()
  now += 300001
  const { view } = await page()
  assert.equal(calls, 1)
  assert.equal(view.get('#open-library-query').element.value, 'modern')
  assert.match(view.text(), outcome === 'success' ? /A modern book/ : outcome === 'empty' ? /No supported Works/ : /temporarily unavailable/)
})

test('Open Library preserves a nonempty unsubmitted draft with its displayed results after unmount', async () => {
  let calls = 0
  globalThis.fetch = async () => { calls++; return ok(response()) }
  const first = await page()
  await first.view.get('#open-library-query').setValue('Unsubmitted draft')
  first.view.unmount()
  const { view } = await page()
  assert.equal(view.get('#open-library-query').element.value, 'Unsubmitted draft')
  assert.match(view.text(), /A modern book/)
  assert.equal(calls, 1)
})

test('Open Library clear preserves visible cards, removes only q and returns idle without searching', async () => {
  let calls = 0
  globalThis.fetch = async () => { calls++; return ok(response()) }
  const { view, router } = await page('/discover?type=book&provider=open-library&q=modern&lang=nl&mode=strict')
  await view.get('#open-library-query').setValue('')
  assert.equal(view.get('#open-library-query').element.value, '')
  await flushPromises()
  assert.match(view.text(), /A modern book/)
  assert.match(view.text(), /shown for “modern”/)
  await view.get('form').trigger('submit')
  await flushPromises()
  assert.match(view.text(), /A modern book/)
  assert.equal(router.currentRoute.value.query.q, undefined)
  assert.equal(router.currentRoute.value.query.lang, 'nl')
  assert.equal(calls, 1)
  await router.push('/library')
  await router.push('/discover?type=book&provider=open-library&lang=nl&mode=strict')
  await flushPromises()
  assert.match(view.text(), /Enter a title, author or ISBN/)
  assert.equal(view.find('.open-library-work').exists(), false)
  assert.equal(calls, 1)
  await view.get('#open-library-query').setValue('modern')
  await view.get('form').trigger('submit')
  await flushPromises()
  assert.equal(calls, 2)
  assert.match(view.text(), /A modern book/)
})

test('Open Library clear rejects late display/cache writes and permits a fresh same-query search', async () => {
  const completions = []
  globalThis.fetch = () => new Promise(resolve => completions.push(resolve))
  const { view, router } = await page()
  await view.get('#open-library-query').setValue('')
  await flushPromises()
  assert.doesNotMatch(view.text(), /Searching Open Library/)
  await view.get('#open-library-query').setValue('modern')
  await view.get('form').trigger('submit')
  await flushPromises()
  assert.equal(completions.length, 2)
  completions[1](ok(response([{ ...work, workTitle: 'Current result' }])))
  await flushPromises()
  completions[0](ok(response([{ ...work, workTitle: 'Stale result' }])))
  await flushPromises()
  assert.match(view.text(), /Current result/)
  assert.doesNotMatch(view.text(), /Stale result/)
  await router.push('/library')
  await router.push('/discover?provider=open-library&q=modern')
  await flushPromises()
  assert.equal(completions.length, 2)
  assert.match(view.text(), /Current result/)
})

test('Open Library display snapshots stay bounded after API cache expiry', async t => {
  let now = Date.now()
  t.mock.method(Date, 'now', () => now)
  let calls = 0
  globalThis.fetch = async () => { calls++; return ok(response()) }
  const { router } = await page()
  for (let i = 0; i < 20; i++) {
    await router.push(`/discover?provider=open-library&q=selection${i}`)
    await flushPromises()
  }
  now += 300001
  await router.push('/library')
  await router.push('/discover?provider=open-library&q=selection19')
  await flushPromises()
  assert.equal(calls, 21)
  await router.push('/discover?provider=open-library&q=modern')
  await flushPromises()
  assert.equal(calls, 22)
})

test('enabled default Open Library failures never select or request Google automatically', async () => {
  const calls = []
  globalThis.fetch = async path => { calls.push(path); return { ok: false, status: 503, json: async () => ({ error: { code: 'provider_unavailable' } }) } }
  const { view } = await page('/discover?type=book&q=modern', DiscoverView, { openLibraryEnabled: true })
  assert.equal(view.get('#book-provider').element.value, 'open-library')
  assert.match(view.text(), /temporarily unavailable/)
  assert.equal(calls.length, 1)
  assert.ok(calls[0].startsWith('/api/v1/pilot/open-library/'))
})

test('pilot 401 and 403 explain access without expiring the session or automatically retrying', async () => {
  let expirations = 0
  let calls = 0
  setSessionExpiredHandler(() => { expirations++; currentUser.value = null })
  const user = { id: '10', email: 'fixture@example.test' }
  currentUser.value = user
  try {
    for (const [status, code, message] of [
      [401, 'unauthenticated', 'Open Library access currently requires sign-in.'],
      [403, 'forbidden', 'Open Library is not available for this account.'],
    ]) {
      clearOpenLibraryCache()
      globalThis.fetch = async () => {
        calls++
        return { ok: false, status, json: async () => ({ error: { code } }) }
      }
      const { view } = await page()
      assert.equal(view.get('[role="alert"]').text(), message)
      assert.equal(currentUser.value.id, user.id)
      view.unmount()
    }
    assert.equal(calls, 2)
    assert.equal(expirations, 0)
  } finally {
    setSessionExpiredHandler(null)
  }
})

test('blocked Open Library sends zero requests and Google remains separately functional', async () => {
  const calls = []
  globalThis.fetch = async path => { calls.push(path); return { ok: true, json: async () => ({ items: [{ id: 'volume1', volumeInfo: { title: 'Google volume' } }] }) } }
  const { view } = await page('/discover?provider=open-library&q=modern', DiscoverView, {})
  assert.match(view.text(), /Open Library discovery is currently unavailable/)
  assert.equal(view.get('#open-library-query').attributes('disabled'), '')
  assert.equal(calls.length, 0)
  await view.get('#book-provider').setValue('google-books')
  await flushPromises()
  assert.equal(calls.length, 1)
  assert.ok(calls[0].startsWith('https://www.googleapis.com/'))
  assert.match(view.text(), /Google volume/)
  assert.equal(view.get('.google-attribution img').attributes('alt'), 'Powered by Google')
  assert.equal(view.get('.book-provider-link').attributes('href'), 'https://books.google.com/books?id=volume1')
  assert.equal(view.find('#book-search-sort').exists(), false)
  await view.get('#book-provider').setValue('open-library')
  await flushPromises()
  assert.equal(calls.length, 1)
  assert.equal(view.find('.google-attribution').exists(), false)
})

test('Work and edition dates/identities remain separate; preview has no write and offers authenticated saving separately', async () => {
  const calls = []
  globalThis.fetch = async (path, options) => { calls.push([path, options]); return ok(response()) }
  const { view, router } = await page()
  assert.match(view.text(), /First publication \(Work\): 2024/)
  assert.match(view.text(), /Edition publication: 2025-03/)
  assert.match(view.text(), /Author information unavailable/)
  assert.match(view.text(), /ISBN: Unavailable/)
  assert.match(view.text(), /No cover available/)
  assert.match(view.text(), /not a complete edition catalogue/)
  const choose = view.findAll('button').find(button => button.text() === 'Use this edition for preview')
  await choose.trigger('click')
  assert.match(view.get('article [role="status"]').text(), /OL1W \/ OL2M/)
  assert.equal(router.resolve(view.get('.edition-save a.library-add-button').attributes('href')).query.returnTo,
    '/discover?type=book&q=modern&provider=open-library#result-OL1W.OL2M')
  assert.equal(calls.length, 1)
  assert.equal(calls[0][1].method, 'GET')
  await view.get('#open-library-language').setValue('tr')
  await flushPromises()
  assert.equal(router.currentRoute.value.query.lang, 'tr')
  assert.equal(view.find('article [role="status"]').exists(), false)
  assert.equal(new URL(calls.at(-1)[0], 'http://localhost').searchParams.get('language'), 'tr')
  await view.get('#open-library-mode').setValue('strict')
  await flushPromises()
  assert.equal(router.currentRoute.value.query.mode, 'strict')
  await view.get('#open-library-field').setValue('isbn')
  await flushPromises()
  assert.match(view.get('[role="alert"]').text(), /valid ISBN/)
})

test('an enabled Open Library view does not read the Library before an edition is displayed; switching rejects its late result', async () => {
  const calls = []
  let finish
  globalThis.fetch = path => {
    calls.push(path)
    if (path.startsWith('/api/v1/pilot/open-library/')) return new Promise(resolve => { finish = resolve })
    if (path.startsWith('https://www.googleapis.com/')) return Promise.resolve({ ok: true, json: async () => ({ totalItems: 0 }) })
    throw new Error(`Unexpected request: ${path}`)
  }
  currentUser.value = { id: '1', email: 'fixture@example.test' }
  const { view, router } = await page('/discover?provider=open-library&q=modern&lang=nl&mode=strict', DiscoverView, { openLibraryEnabled: true })
  assert.equal(calls.length, 1)
  assert.ok(calls[0].startsWith('/api/v1/pilot/open-library/search?'))
  currentUser.value = null
  await view.get('#book-provider').setValue('google-books')
  await flushPromises()
  assert.equal(calls.length, 2)
  assert.ok(calls[1].startsWith('https://www.googleapis.com/'))
  finish(ok(response()))
  await flushPromises()
  assert.match(view.text(), /No books found/)
  assert.doesNotMatch(view.text(), /A modern book/)
  assert.equal(router.currentRoute.value.query.provider, 'google-books')
  assert.equal(router.currentRoute.value.query.lang, undefined)
})

test('a returned cover keeps Work provenance and a failed image becomes an honest placeholder', async () => {
  const { view } = await page('/discover', WorkCard, { work: { ...work,
    cover: { id: 100, url: 'https://covers.openlibrary.org/b/id/100-M.jpg?default=false' },
    provenance: { cover: { field: 'cover_i', state: 'present' } } } })
  assert.match(view.text(), /Work cover; edition cover unavailable/)
  assert.equal(view.get('.edition-details').element.open, false)
  assert.equal(view.get('.edition-details').element.contains(view.get('dl').element), true)
  assert.equal(view.get('.open-library-work__intro').text().includes('OL1W'), false)
  await view.get('summary').trigger('click')
  assert.equal(view.get('.edition-details').element.open, true)
  assert.match(view.get('.edition-details__metadata').text(), /Work: OL1W/)
  assert.match(view.get('.edition-details__metadata--edition').text(), /Edition: OL2M/)
  await view.get('img').trigger('error')
  assert.match(view.text(), /No cover available/)
  assert.equal(view.find('img').exists(), false)
})

test('missing edition and conflicting language metadata cannot become a selectable edition', async () => {
  for (const selectedEdition of [null, { ...work.selectedEdition, title: null },
    ...['OL1W', 'OL0M', '/books/OL2M'].map(editionId => ({ ...work.selectedEdition, editionId })),
    ...['inconsistent', 'mismatch', 'ambiguous'].map(languageStatus => ({ ...work.selectedEdition, languageStatus }))]) {
    const view = mount(WorkCard, { props: { work: { ...work, selectedEdition } } })
    mounted.push(view)
    const buttons = view.findAll('button')
    assert.ok(!buttons.length || buttons[0].attributes('disabled') !== undefined)
    assert.match(view.get('.open-library-work__unavailable').text(), /cannot be saved/)
    assert.equal(view.get('.open-library-work__unavailable').element.closest('details'), null)
    assert.equal(view.find('.edition-save').exists(), false)
  }
})

test('authenticated saving uses only the exact Edition identity, deduplicates clicks and reports existing membership', async () => {
  currentUser.value = { id: '10', email: 'fixture@example.test' }
  const item = { media: { source: 'open-library', mediaType: 'book', sourceId: 'OL2M', title: 'Trusted edition' },
    userMedia: { id: '50', mediaKey: 'open-library:book:OL2M', status: 'want-to-read', rating: null } }
  let complete
  const writes = []
  globalThis.fetch = async (path, options) => {
    if (path === '/api/v1/library' && options.method === 'GET') return ok([])
    if (path === '/api/v1/auth/csrf') return ok({ csrfToken: 'synthetic-token' })
    if (path === '/api/v1/library') {
      writes.push(options)
      return new Promise(resolve => { complete = resolve })
    }
    return ok(response())
  }
  const { view } = await page()
  const button = view.get('.library-add-button')
  assert.equal(button.text(), 'Add to Library')
  assert.equal(button.element.closest('details'), null)
  assert.equal(view.get('.edition-details').element.open, false)
  assert.match(view.get('.open-library-work__save .open-library-work__language').text(), /Edition language: Dutch/)
  assert.equal(view.findAll('.edition-save').length, 1)
  await view.get('.edition-details summary').trigger('click')
  assert.equal(view.findAll('.edition-save').length, 1)
  await view.get('.edition-details summary').trigger('click')
  await button.trigger('click')
  await flushPromises()
  assert.equal(button.text(), 'Adding…')
  await button.trigger('click')
  assert.equal(writes.length, 1)
  assert.deepEqual(JSON.parse(writes[0].body), { media: { source: 'open-library', mediaType: 'book', sourceId: 'OL2M' } })
  assert.equal(writes[0].headers['X-CSRF-Token'], 'synthetic-token')
  complete(ok({ added: true, item }))
  await flushPromises()
  assert.equal(button.text(), 'In Library')
  assert.match(view.text(), /Selected edition added to Library/)
  assert.equal(view.get('.edition-save .inline-link').attributes('href'), '/media/book/open-library/OL2M')
  view.unmount()
  const next = await page()
  assert.equal(next.view.get('.library-add-button').text(), 'In Library')
  assert.equal(writes.length, 1)
})

test('quick-add labels the selected Edition languages without inferring missing catalogue tags', async () => {
  for (const [languages, label] of [[['eng', 'tur'], 'English, Turkish'], [[], 'Not supplied'], [['fre'], 'fre']]) {
    const { view } = await page('/discover', WorkCard, { work: { ...work,
      selectedEdition: { ...work.selectedEdition, languages, languageStatus: 'unverified' } } })
    assert.equal(view.get('.open-library-work__language').text(), `Edition language: ${label}`)
    assert.equal(view.get('.edition-save .library-add-button').element.closest('details'), null)
    assert.equal(view.get('.edition-details').element.open, false)
  }
})

test('unknown Library membership stays disabled while loading and recovers through an explicit retry', async () => {
  currentUser.value = { id: '10', email: 'fixture@example.test' }
  let finish
  let reads = 0
  let writes = 0
  globalThis.fetch = async (path, options) => {
    if (path === '/api/v1/library' && options.method === 'GET') {
      reads++
      if (reads === 1) return new Promise(resolve => { finish = resolve })
      return ok([{ media: { source: 'open-library', mediaType: 'book', sourceId: 'OL2M' },
        userMedia: { id: '50', mediaKey: 'open-library:book:OL2M', status: 'reading', rating: 0.5 } }])
    }
    if (options.method === 'POST') writes++
    return ok(response())
  }
  const { view } = await page()
  assert.equal(view.get('.library-add-button').text(), 'Loading Library…')
  assert.equal(view.get('.library-add-button').attributes('disabled'), '')
  finish({ ok: false, status: 503, json: async () => ({ error: { code: 'service_unavailable' } }) })
  await flushPromises()
  assert.match(view.get('.edition-save [role="alert"]').text(), /Your Library is unavailable/)
  await view.get('.edition-save button').trigger('click')
  await flushPromises()
  assert.equal(view.get('.library-add-button').text(), 'In Library')
  assert.equal(reads, 2)
  assert.equal(writes, 0)
})

test('rejected trusted-cache saves require manual search refresh and preserve library/account boundaries', async () => {
  currentUser.value = { id: '10', email: 'fixture@example.test' }
  let searches = 0
  let writes = 0
  globalThis.fetch = async (path, options) => {
    if (path === '/api/v1/auth/csrf') return ok({ csrfToken: 'synthetic-token' })
    if (path === '/api/v1/library' && options.method === 'GET') return ok([])
    if (path === '/api/v1/library') {
      writes++
      return { ok: false, status: 409, json: async () => ({ error: { code: 'edition_unavailable' } }) }
    }
    searches++
    return ok(response())
  }
  const { view } = await page()
  await view.get('.library-add-button').trigger('click')
  await flushPromises()
  assert.match(view.get('.edition-save [role="alert"]').text(), /Submit the search again/)
  assert.equal(searches, 1)
  assert.equal(writes, 1)
  assert.equal(useLibrary().libraryItems.value.length, 0)
  await view.get('form').trigger('submit')
  await flushPromises()
  assert.equal(searches, 2)
  currentUser.value = null
  await flushPromises()
  assert.match(view.get('.edition-save .library-add-button').attributes('href'), /%23result-OL1W\.OL2M$/)
  assert.equal(useLibrary().libraryItems.value.length, 0)
})

test('an unverifiable card blocks UI and emitted save attempts while unrelated cards remain available', async () => {
  currentUser.value = { id: '10', email: 'fixture@example.test' }
  const writes = []
  globalThis.fetch = async (path, options) => {
    if (path === '/api/v1/auth/csrf') return ok({ csrfToken: 'synthetic-token' })
    if (path === '/api/v1/library' && options.method === 'GET') return ok([])
    if (path === '/api/v1/library') {
      writes.push(JSON.parse(options.body).media.sourceId)
      return { ok: false, status: 409, json: async () => ({ error: { code: 'edition_unavailable' } }) }
    }
    return ok(response([work, { ...work, workId: 'OL3W', selectedEdition: { ...work.selectedEdition, editionId: 'OL4M' } }]))
  }
  const { view } = await page()
  const cards = view.findAll('.open-library-work')
  const rejected = cards[0].getComponent(LibraryAddButton)
  await rejected.trigger('click')
  await flushPromises()
  assert.equal(rejected.attributes('disabled'), '')
  assert.equal(cards[0].get('.edition-save__renew').attributes('disabled'), undefined)
  for (let attempt = 0; attempt < 3; attempt++) rejected.vm.$emit('add')
  await rejected.trigger('click')
  await flushPromises()
  assert.deepEqual(writes, ['OL2M'])
  assert.equal(cards[1].get('.library-add-button').attributes('disabled'), undefined)
  assert.equal(cards[1].find('.edition-save__renew').exists(), false)
  await cards[1].get('.library-add-button').trigger('click')
  await flushPromises()
  assert.deepEqual(writes, ['OL2M', 'OL4M'])
  await view.get('#open-library-query').setValue('')
  await flushPromises()
  assert.equal(cards[0].get('.edition-save__renew').attributes('disabled'), '')
  rejected.vm.$emit('add')
  await flushPromises()
  assert.equal(writes.length, 2)
})

test('other save errors retain explicit retries instead of locking the Edition', async () => {
  currentUser.value = { id: '10', email: 'fixture@example.test' }
  let writes = 0
  globalThis.fetch = async (path, options) => {
    if (path === '/api/v1/auth/csrf') return ok({ csrfToken: 'synthetic-token' })
    if (path === '/api/v1/library' && options.method === 'GET') return ok([])
    if (path === '/api/v1/library') {
      writes++
      return { ok: false, status: 500, json: async () => ({ error: { code: 'internal_error' } }) }
    }
    return ok(response())
  }
  const { view } = await page()
  await view.get('.library-add-button').trigger('click')
  await flushPromises()
  assert.equal(view.get('.library-add-button').attributes('disabled'), undefined)
  assert.equal(view.find('.edition-save__renew').exists(), false)
  await view.get('.library-add-button').trigger('click')
  await flushPromises()
  assert.equal(writes, 2)
})

test('a late unverifiable rejection cannot disable a new account card', async () => {
  currentUser.value = { id: '10', email: 'fixture@example.test' }
  let finish
  let writes = 0
  globalThis.fetch = async (path, options) => {
    if (path === '/api/v1/auth/csrf') return ok({ csrfToken: 'synthetic-token' })
    if (path === '/api/v1/library' && options.method === 'GET') return ok([])
    if (path === '/api/v1/library') { writes++; return new Promise(resolve => { finish = resolve }) }
    return ok(response())
  }
  const { view } = await page()
  await view.get('.library-add-button').trigger('click')
  await flushPromises()
  currentUser.value = { id: '20', email: 'other@example.test' }
  await flushPromises()
  finish({ ok: false, status: 409, json: async () => ({ error: { code: 'edition_unavailable' } }) })
  await flushPromises()
  assert.equal(view.get('.library-add-button').attributes('disabled'), undefined)
  assert.equal(view.find('.edition-save__renew').exists(), false)
  assert.equal(writes, 1)
})

for (const nextEdition of ['same', 'changed', 'missing']) test(`Search again renews the submitted options, isolates drafts and requires manual saving (${nextEdition})`, async () => {
  currentUser.value = { id: '10', email: 'fixture@example.test' }
  const searches = []
  const writes = []
  let finish
  globalThis.fetch = async (path, options) => {
    if (path === '/api/v1/auth/csrf') return ok({ csrfToken: 'synthetic-token' })
    if (path === '/api/v1/library' && options.method === 'GET') return ok([])
    if (path === '/api/v1/library') {
      writes.push(JSON.parse(options.body))
      return { ok: false, status: 409, json: async () => ({ error: { code: 'edition_unavailable' } }) }
    }
    searches.push(path)
    if (searches.length === 2) return new Promise(resolve => { finish = resolve })
    return ok(response())
  }
  const { view, router } = await page('/discover?type=book&provider=open-library&q=modern&field=title&lang=nl&mode=strict')
  await view.get('#open-library-query').setValue('Unrelated unsent draft')
  await view.get('.library-add-button').trigger('click')
  await flushPromises()
  assert.equal(searches.length, 1)
  assert.equal(view.get('.library-add-button').attributes('disabled'), '')
  const renew = view.get('.edition-save__renew').element
  renew.click()
  renew.click()
  await flushPromises()
  assert.equal(searches.length, 2)
  assert.equal(searches[1], searches[0])
  assert.equal(view.findAll('.library-add-button').length, 0)
  assert.equal(view.get('button[type=submit]').attributes('disabled'), '')
  assert.equal(router.currentRoute.value.query.q, 'modern')
  const selectedEdition = nextEdition === 'missing' ? null : { ...work.selectedEdition, editionId: nextEdition === 'same' ? 'OL2M' : 'OL3M' }
  finish(ok(response(nextEdition === 'missing' ? [] : [{ ...work, selectedEdition }])))
  await flushPromises()
  assert.equal(view.get('#open-library-query').element.value, 'Unrelated unsent draft')
  assert.equal(writes.length, 1)
  assert.equal(view.find('.edition-save__renew').exists(), false)
  if (nextEdition === 'missing') {
    assert.equal(view.find('.library-add-button').exists(), false)
    assert.match(view.text(), /No supported Works/)
  } else {
    assert.equal(view.get('.library-add-button').attributes('disabled'), undefined)
    await view.get('.library-add-button').trigger('click')
    await flushPromises()
    assert.equal(writes.length, 2)
    assert.equal(writes[1].media.sourceId, selectedEdition.editionId)
  }
})

test('renewal failures use existing cooldown/error feedback; expiry never retries or saves automatically', async t => {
  t.mock.timers.enable({ apis: ['setTimeout', 'Date'], now: 1000000 })
  currentUser.value = { id: '10', email: 'fixture@example.test' }
  let searches = 0
  let writes = 0
  globalThis.fetch = async (path, options) => {
    if (path === '/api/v1/auth/csrf') return ok({ csrfToken: 'synthetic-token' })
    if (path === '/api/v1/library' && options.method === 'GET') return ok([])
    if (path === '/api/v1/library') { writes++; return { ok: false, status: 409, json: async () => ({ error: { code: 'edition_unavailable' } }) } }
    searches++
    if (searches === 1 || searches === 3) return ok(response())
    return { ok: false, status: 429, headers: new Headers({ 'Retry-After': '90' }), json: async () => ({ error: { code: 'rate_limited' } }) }
  }
  const { view } = await page()
  await view.get('.library-add-button').trigger('click')
  await flushPromises()
  await view.get('.edition-save__renew').trigger('click')
  await flushPromises()
  assert.match(view.get('.catalogue-summary [role=alert]').text(), /Too many searches/)
  assert.equal(view.find('.library-add-button').exists(), false)
  assert.equal(view.get('.catalogue-retry').attributes('disabled'), '')
  await view.get('.catalogue-retry').trigger('click')
  assert.equal(searches, 2)
  t.mock.timers.tick(90000)
  await flushPromises()
  assert.equal(searches, 2)
  assert.equal(view.get('.catalogue-retry').attributes('disabled'), undefined)
  assert.equal(view.find('.library-add-button').exists(), false)
  await view.get('.catalogue-retry').trigger('click')
  await flushPromises()
  assert.equal(searches, 3)
  assert.equal(writes, 1)
  assert.equal(view.get('.library-add-button').attributes('disabled'), undefined)
})

test('failed renewal removes the rejected result until a successful explicit retry returns an eligible Edition', async () => {
  currentUser.value = { id: '10', email: 'fixture@example.test' }
  let searches = 0
  let writes = 0
  globalThis.fetch = async (path, options) => {
    if (path === '/api/v1/auth/csrf') return ok({ csrfToken: 'synthetic-token' })
    if (path === '/api/v1/library' && options.method === 'GET') return ok([])
    if (path === '/api/v1/library') { writes++; return { ok: false, status: 409, json: async () => ({ error: { code: 'edition_unavailable' } }) } }
    searches++
    return searches === 2 ? { ok: false, status: 502, json: async () => ({ error: { code: 'provider_error' } }) } : ok(response())
  }
  const { view, router } = await page()
  await view.get('.library-add-button').trigger('click')
  await flushPromises()
  assert.equal(view.get('.library-add-button').attributes('disabled'), '')
  await view.get('.edition-save__renew').trigger('click')
  await flushPromises()
  assert.equal(view.find('.library-add-button').exists(), false)
  assert.match(view.get('.catalogue-summary [role=alert]').text(), /unsupported data/)
  await router.push('/library')
  await router.push('/discover?provider=open-library&q=modern')
  await flushPromises()
  assert.equal(searches, 2)
  assert.equal(view.find('.library-add-button').exists(), false)
  await view.get('.catalogue-retry').trigger('click')
  await flushPromises()
  assert.equal(view.get('.library-add-button').attributes('disabled'), undefined)
  assert.equal(searches, 3)
  assert.equal(writes, 1)
})

test('a late renewal cannot replace another query or a remounted provider', async () => {
  currentUser.value = { id: '10', email: 'fixture@example.test' }
  let searches = 0
  let finish
  globalThis.fetch = async (path, options) => {
    if (path === '/api/v1/auth/csrf') return ok({ csrfToken: 'synthetic-token' })
    if (path === '/api/v1/library' && options.method === 'GET') return ok([])
    if (path === '/api/v1/library') return { ok: false, status: 409, json: async () => ({ error: { code: 'edition_unavailable' } }) }
    searches++
    if (searches === 2) return new Promise(resolve => { finish = resolve })
    return ok(response([{ ...work, workTitle: searches === 1 ? 'Old Work' : 'Current Work' }]))
  }
  const { view, router } = await page()
  await view.get('.library-add-button').trigger('click')
  await flushPromises()
  await view.get('.edition-save__renew').trigger('click')
  await flushPromises()
  await router.push('/discover?provider=open-library&q=current')
  await flushPromises()
  finish(ok(response([{ ...work, workTitle: 'Late renewed Work' }])))
  await flushPromises()
  assert.match(view.text(), /Current Work/)
  assert.doesNotMatch(view.text(), /Late renewed Work/)
  view.unmount()
  const next = await page('/discover?provider=open-library&q=current')
  assert.match(next.view.text(), /Current Work/)
  assert.equal(searches, 3)
})

test('returning during renewal deduplicates the pending search and never restores the rejected display', async () => {
  currentUser.value = { id: '10', email: 'fixture@example.test' }
  let searches = 0
  let finish
  globalThis.fetch = async (path, options) => {
    if (path === '/api/v1/auth/csrf') return ok({ csrfToken: 'synthetic-token' })
    if (path === '/api/v1/library' && options.method === 'GET') return ok([])
    if (path === '/api/v1/library') return { ok: false, status: 409, json: async () => ({ error: { code: 'edition_unavailable' } }) }
    searches++
    if (searches === 2) return new Promise(resolve => { finish = resolve })
    return ok(response())
  }
  const first = await page()
  await first.view.get('.library-add-button').trigger('click')
  await flushPromises()
  await first.view.get('.edition-save__renew').trigger('click')
  first.view.unmount()
  const next = await page()
  assert.equal(searches, 2)
  assert.equal(next.view.find('.edition-save').exists(), false)
  assert.match(next.view.text(), /Searching Open Library/)
  finish(ok(response([{ ...work, workTitle: 'Renewed Work', selectedEdition: { ...work.selectedEdition, editionId: 'OL3M' } }])))
  await flushPromises()
  assert.match(next.view.text(), /Renewed Work/)
  assert.equal(next.view.find('.edition-save__renew').exists(), false)
  assert.equal(searches, 2)
})

test('a save rejection and renewal preserve another query containing the same Edition; clear disables recovery', async () => {
  currentUser.value = { id: '10', email: 'fixture@example.test' }
  let searches = 0
  globalThis.fetch = async (path, options) => {
    if (path === '/api/v1/auth/csrf') return ok({ csrfToken: 'synthetic-token' })
    if (path === '/api/v1/library' && options.method === 'GET') return ok([])
    if (path === '/api/v1/library') return { ok: false, status: 409, json: async () => ({ error: { code: 'edition_unavailable' } }) }
    searches++
    return ok(response())
  }
  const { searchOpenLibrary } = await import('../src/services/openLibrary.js')
  await searchOpenLibrary('other')
  const { view } = await page()
  await view.get('.library-add-button').trigger('click')
  await flushPromises()
  await searchOpenLibrary('other')
  assert.equal(searches, 2)
  await view.get('.edition-save__renew').trigger('click')
  await flushPromises()
  await searchOpenLibrary('other')
  assert.equal(searches, 3)
  await view.get('.library-add-button').trigger('click')
  await flushPromises()
  await view.get('#open-library-query').setValue('')
  await flushPromises()
  assert.equal(view.get('.edition-save__renew').attributes('disabled'), '')
  await view.get('.edition-save__renew').trigger('click')
  assert.equal(searches, 3)
})

test('edition eligibility explains only known identity, title and language rejection reasons', async () => {
  for (const [changes, reason] of [
    [{ editionId: 'OL2W' }, /identity is missing or unsupported/],
    [{ title: ' ' }, /title is missing/],
    [{ languageStatus: 'inconsistent' }, /language information conflicts/],
    [{ languageStatus: 'mismatch' }, /do not match the requested language/],
    [{ languageStatus: 'ambiguous' }, /language tags are ambiguous/],
  ]) {
    const { view } = await page('/discover', WorkCard, { work: { ...work, selectedEdition: { ...work.selectedEdition, ...changes } } })
    assert.match(view.get('.open-library-work__unavailable').text(), reason)
    assert.equal(view.find('.edition-save').exists(), false)
  }
})

test('save rate/storage errors wait for manual retry and discard a response after an account transition', async t => {
  t.mock.timers.enable({ apis: ['setTimeout'] })
  currentUser.value = { id: '10', email: 'fixture@example.test' }
  let writes = 0
  let complete
  globalThis.fetch = async (path, options) => {
    if (path === '/api/v1/auth/csrf') return ok({ csrfToken: 'synthetic-token' })
    if (path === '/api/v1/library' && options.method === 'GET') return ok([])
    if (path === '/api/v1/library') {
      writes++
      if (writes === 1) return { ok: false, status: 429, headers: new Headers({ 'Retry-After': '90' }), json: async () => ({ error: { code: 'rate_limited' } }) }
      return new Promise(resolve => { complete = resolve })
    }
    return ok(response())
  }
  const { view } = await page()
  await view.get('.library-add-button').trigger('click')
  await flushPromises()
  assert.match(view.get('.edition-save [role="alert"]').text(), /wait/)
  assert.equal(view.get('.library-add-button').attributes('disabled'), '')
  t.mock.timers.tick(90000)
  await flushPromises()
  assert.equal(writes, 1)
  await view.get('.library-add-button').trigger('click')
  await flushPromises()
  currentUser.value = { id: '20', email: 'other@example.test' }
  complete(ok({ added: true, item: { media: {}, userMedia: { id: '50', mediaKey: 'open-library:book:OL2M' } } }))
  await flushPromises()
  assert.equal(useLibrary().libraryItems.value.length, 0)
  assert.doesNotMatch(view.text(), /Selected edition added/)
})

test('loading, empty and omission counts remain distinct; explicit retry renews even a cached empty result', async () => {
  let finish
  let calls = 0
  globalThis.fetch = () => { calls++; return new Promise(resolve => { finish = resolve }) }
  const { view } = await page()
  assert.match(view.get('[role="status"]').text(), /Searching Open Library/)
  assert.equal(view.get('button[type="submit"]').attributes('disabled'), '')
  finish(ok(response([], { language: 2 })))
  await flushPromises()
  assert.match(view.text(), /No supported Works found/)
  assert.match(view.text(), /2 language mismatch\/unknown/)
  await view.get('form').trigger('submit')
  await flushPromises()
  assert.equal(calls, 2)
  finish(ok(response()))
  await flushPromises()
  assert.match(view.text(), /A modern book/)
})

test('rate-limited and busy states respect cooldown, with no automatic retry after the deadline', async t => {
  t.mock.timers.enable({ apis: ['setTimeout', 'Date'], now: 1000000 })
  for (const [status, code, seconds, text] of [[429, 'rate_limited', 60, /Too many searches/], [503, 'provider_busy', 2, /shared provider budget/], [503, 'provider_unavailable', 60, /temporarily unavailable/]]) {
    let calls = 0
    globalThis.fetch = async () => { calls++; return { ok: false, status, headers: new Headers({ 'Retry-After': String(seconds) }), json: async () => ({ error: { code } }) } }
    const { view, router } = await page()
    assert.match(view.get('[role="alert"]').text(), text)
    assert.equal(view.findAll('button').at(-1).attributes('disabled'), '')
    await view.get('form').trigger('submit')
    await router.push('/discover?provider=open-library&q=other')
    await flushPromises()
    assert.equal(calls, 1)
    t.mock.timers.tick(seconds * 1000 - 1)
    await flushPromises()
    assert.equal(view.findAll('button').at(-1).attributes('disabled'), '')
    assert.equal(calls, 1)
    t.mock.timers.tick(2)
    await flushPromises()
    assert.equal(view.findAll('button').at(-1).attributes('disabled'), undefined)
    assert.equal(calls, 1)
    globalThis.fetch = async () => { calls++; return ok(response()) }
    await view.findAll('button').at(-1).trigger('click')
    await flushPromises()
    assert.equal(calls, 2)
    assert.equal(view.findAll('article').length, 1)
    view.unmount()
    clearOpenLibraryCache()
  }
})

test('late search responses cannot replace a newer language selection or a disposed view', async () => {
  let finish
  const calls = []
  globalThis.fetch = path => {
    calls.push(path)
    if (calls.length === 1) return new Promise(resolve => { finish = resolve })
    return Promise.resolve(ok(response([{ ...work, workTitle: 'Current Turkish result' }])))
  }
  const { view } = await page()
  await view.get('#open-library-language').setValue('tr')
  await flushPromises()
  finish(ok(response([{ ...work, workTitle: 'Stale result' }])))
  await flushPromises()
  assert.match(view.text(), /Current Turkish result/)
  assert.doesNotMatch(view.text(), /Stale result/)
  assert.ok(calls.every(path => path.startsWith('/api/v1/pilot/open-library/search?')))
})

test('cooldown survives provider unmounts and honors a longer Retry-After without automatic requests', async t => {
  t.mock.timers.enable({ apis: ['setTimeout', 'Date'], now: 1000000 })
  let calls = 0
  globalThis.fetch = async () => {
    calls++
    return { ok: false, status: 429, headers: new Headers({ 'Retry-After': '90' }), json: async () => ({ error: { code: 'rate_limited' } }) }
  }
  const first = await page()
  first.view.unmount()
  const { view } = await page()
  assert.equal(calls, 1)
  assert.equal(view.get('button[type="submit"]').attributes('disabled'), '')
  t.mock.timers.tick(89999)
  await flushPromises()
  assert.equal(view.findAll('button').at(-1).attributes('disabled'), '')
  t.mock.timers.tick(1)
  await flushPromises()
  assert.equal(view.findAll('button').at(-1).attributes('disabled'), undefined)
  assert.equal(calls, 1)
  globalThis.fetch = async () => { calls++; return ok(response()) }
  await view.findAll('button').at(-1).trigger('click')
  await flushPromises()
  assert.equal(calls, 2)
})
