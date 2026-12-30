import test from 'node:test'
import assert from 'node:assert/strict'
import { validateAuthReturn } from '../src/router/authReturn.js'

test('authentication returns only to public media, Discover, and approved account landing or creation pages', () => {
  for (const path of ['/library', '/lists', '/media/book/google-books/test-1', '/media/book/open-library/OL202M',
    '/media/movie/tmdb/42', '/media/tv/tmdb/42', '/media/game/rawg/42']) {
    assert.deepEqual(validateAuthReturn(path), { path })
  }
  assert.deepEqual(validateAuthReturn('/lists?create=1'), { path: '/lists', query: { create: '1' } })
  for (const path of ['/tier-lists', '/tier-lists/new']) {
    assert.equal(validateAuthReturn(path), null)
    assert.deepEqual(validateAuthReturn(path, { tierListsEnabled: true }), { path })
  }
})

test('Discover return parameters are scoped to the provider and media type', () => {
  const cases = [
    ['/discover?type=book&provider=google-books&q=R%C3%BCya+%26+friends&field=author&lang=tr&sort=newest#result-test-1',
      { type: 'book', provider: 'google-books', q: 'Rüya & friends', field: 'author', lang: 'tr', sort: 'newest' }, '#result-test-1'],
    ['/discover?type=book&provider=open-library&q=lantern&lang=nl&mode=strict#result-OL101W.OL202M',
      { type: 'book', provider: 'open-library', q: 'lantern', lang: 'nl', mode: 'strict' }, '#result-OL101W.OL202M'],
    ['/discover?type=game&q=orbit&resultPlatform=PC&resultYear=2025#result-42',
      { type: 'game', q: 'orbit', resultPlatform: 'PC', resultYear: '2025' }, '#result-42'],
    ['/discover?type=game&q=orbit&gameProvider=igdb#result-igdb.42',
      { type: 'game', q: 'orbit', gameProvider: 'igdb' }, '#result-igdb.42'],
    ['/discover?type=tv&q=show&resultLanguage=nl#result-42',
      { type: 'tv', q: 'show', resultLanguage: 'nl' }, '#result-42'],
    ['/discover?q=older', { q: 'older' }, ''],
  ]
  for (const [value, query, hash] of cases) {
    assert.deepEqual(validateAuthReturn(value, { openLibraryEnabled: true }), { path: '/discover', query, hash })
  }
  assert.equal(validateAuthReturn(cases[1][0]), null)
})

test('All Discover returns use category-qualified card identities and the selected book catalogue', () => {
  for (const [provider, id] of [
    ['google-books', 'movie.42'], ['open-library', 'tv.42'], ['open-library', 'game.42'],
    ['google-books', 'book.test-1'], ['open-library', 'book.OL101W.OL202M'],
  ]) {
    const query = { type: 'all', q: 'lantern', provider }
    const hash = `#result-${id}`
    assert.deepEqual(validateAuthReturn(`/discover?${new URLSearchParams(query)}${hash}`, { openLibraryEnabled: true }),
      { path: '/discover', query, hash })
  }
  for (const suffix of ['provider=other#result-movie.42', 'provider=google-books#result-42',
    'provider=google-books#result-movie.test-1', 'provider=google-books&field=title#result-book.test-1',
    'provider=open-library#result-book.OL101W.OL202M']) {
    assert.equal(validateAuthReturn(`/discover?type=all&q=lantern&${suffix}`), null)
  }
  assert.equal(validateAuthReturn('/discover?type=all#result-movie.42'), null)
})

test('invalid inputs never resolve to redirects, authentication loops, private details, or unsupported media', () => {
  for (const value of [
    null, ['/library', '/discover'], 'https://example.test/discover', '//example.test/library',
    '/\\example.test/library', '/%5cexample.test/library', '%2flibrary', '/%252flibrary',
    '/discover/../library', '/%2e%2e/library', '/library/', '/Library', '/library\n',
    '/login', '/register?returnTo=%2Flibrary', '/profile', '/lists/202', '/tier-lists/202', '/shared/lists',
    '/lists?create=0', '/discover??q=book', '/discover?q=%C0%AF', '/discover?q=%', '/discover?q=x%0d%0a',
    '/discover?q=one&q=two', '/discover?q=one&%71=two', '/discover?__proto__=x',
    '/discover?returnTo=%2Flibrary', '/discover?type=book&provider=other', '/discover?type=game&mode=strict',
    '/discover?type=movie&resultPlatform=PC', '/discover?q=x#main-content',
    '/discover?type=game&gameProvider=igdb&q=x#result-42', '/discover?type=game&q=x#result-igdb.42',
    '/discover?type=all&gameProvider=igdb&q=x', '/discover?type=game&gameProvider=igdb&q=x#result-igdb.2147483648',
    '/discover?type=game&gameProvider=igdb#result-igdb.42',
    '/discover?type=tv&q=x#result-%34%32', '/discover?type=book&provider=open-library&q=x#result-OL2M.OL3W',
    '/discover?q=' + 'x'.repeat(201), '/media/book/open-library/OL101W', '/media/game/tmdb/42',
    '/media/book/google-books/%2Ftest', '/media/movie/tmdb/42?returnTo=%2Flibrary',
  ]) {
    assert.equal(validateAuthReturn(value, { openLibraryEnabled: true, tierListsEnabled: true }), null, String(value))
  }
})
