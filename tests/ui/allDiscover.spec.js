import { capture, checkLayout, expect, openLibraryResult, openLibraryWork, test } from './fixtures.js'
import { fullApp } from './fullAppFixture.js'

const group = (page, name) => page.getByRole('region', { name, exact: true })
const selectAll = page => page.getByRole('group', { name: 'Choose a discovery type' }).getByRole('button', { name: 'All', exact: true }).click()
const searchButton = page => page.getByRole('button', { name: 'Search', exact: true })
const counts = sandbox => ['movie', 'tv', 'game'].map(type =>
  sandbox.apiCalls.filter(call => call === `GET /api/v1/discover/${type}`).length).concat(sandbox.googleRequests, sandbox.pilotRequests)

test('All Discover submits once, displays partial groups, and retries only the failed group', async ({ page, sandbox }, info) => {
  const { records } = fullApp(sandbox)
  let releaseMovies
  const moviesPending = new Promise(resolve => { releaseMovies = resolve })
  sandbox.apiResponses['GET /api/v1/discover/movie'] = async () => {
    await moviesPending
    return { json: { data: records.movie.slice(0, 2) } }
  }
  sandbox.apiResponses['GET /api/v1/discover/tv'] = { json: { data: [] } }
  sandbox.apiResponses['GET /api/v1/discover/game'] = {
    status: 503, json: { error: { code: 'provider_unavailable' } },
  }
  const started = Date.now()
  await page.clock.setFixedTime(started)
  await page.goto('/discover')
  await expect(page.getByRole('heading', { name: 'Discover movies' })).toBeVisible()
  await selectAll(page)
  const input = page.locator('#all-query')
  await input.pressSequentially('lantern')
  expect(counts(sandbox)).toEqual([0, 0, 0, 0, 0])
  await input.press('Enter')
  await expect(group(page, 'Books').locator('article')).toHaveCount(6)
  await expect(group(page, 'TV Shows')).toContainText('No TV shows found')
  await expect(group(page, 'Games')).toContainText('RAWG is temporarily unavailable')
  await expect(group(page, 'Movies')).toContainText('Searching')
  await input.press('Enter')
  expect(counts(sandbox)).toEqual([1, 1, 1, 1, 0])
  await page.getByRole('button', { name: 'Games', exact: true }).click()
  await expect(page.getByLabel('Game title')).toBeEmpty()
  await selectAll(page)
  await expect(group(page, 'Movies')).toContainText('Searching')
  expect(counts(sandbox)).toEqual([1, 1, 1, 1, 0])
  releaseMovies()
  await expect(group(page, 'Movies').locator('article')).toHaveCount(2)
  await expect(searchButton(page)).toBeDisabled()
  const failedSearch = page.url()
  await input.fill('An unsent draft')
  await group(page, 'Movies').getByRole('link', { name: records.movie[0].title, exact: true }).click()
  await expect(page).toHaveURL('/media/movie/tmdb/200')
  await page.clock.setFixedTime(started + 6 * 60 * 1000)
  await page.getByRole('link', { name: '← Back to Discover' }).click()
  await expect(page).toHaveURL(failedSearch)
  await expect(input).toHaveValue('An unsent draft')
  await expect(group(page, 'Games')).toContainText('RAWG is temporarily unavailable')
  expect(counts(sandbox)).toEqual([1, 1, 1, 1, 0])

  sandbox.apiResponses['GET /api/v1/discover/game'] = { json: { data: records.game.slice(0, 2) } }
  await group(page, 'Games').getByRole('button', { name: 'Retry Games' }).click()
  await expect(group(page, 'Games').locator('article')).toHaveCount(2)
  await expect(input).toHaveValue('An unsent draft')
  await expect(group(page, 'Books').getByAltText('Powered by Google')).toBeVisible()
  await expect(page.getByAltText('TMDB', { exact: true })).toBeVisible()
  await expect(page.getByRole('link', { name: 'RAWG', exact: true })).toBeVisible()
  expect(counts(sandbox)).toEqual([1, 1, 2, 1, 0])
  await checkLayout(page)
  await capture(page, info, 'all-discover-groups', group(page, 'Movies'))

  await input.clear()
  await expect(page).not.toHaveURL(/q=/)
  await expect(group(page, 'Movies')).toHaveCount(0)
  await page.getByRole('button', { name: 'Games', exact: true }).click()
  await expect(page.getByLabel('Game title')).toBeEmpty()
  await selectAll(page)
  await expect(input).toBeEmpty()
  expect(counts(sandbox)).toEqual([1, 1, 2, 1, 0])
})

test('All Discover uses the Books catalogue choice and ignores a late response after a provider change', async ({ page, sandbox }) => {
  fullApp(sandbox)
  sandbox.openLibraryHarness = true
  let releaseBooks
  const booksPending = new Promise(resolve => { releaseBooks = resolve })
  sandbox.pilotRespond = async () => {
    await booksPending
    return { json: { data: openLibraryResult([{ ...openLibraryWork, workTitle: 'Late Open Library Work' }]) } }
  }
  await page.goto('/tests/ui/open-library.html?type=book&provider=google-books')
  const provider = page.getByLabel('Book catalogue')
  await selectAll(page)
  await expect(provider).toHaveValue('google-books')
  await provider.selectOption('open-library')
  await expect(provider).toHaveValue('open-library')
  const input = page.locator('#all-query')
  await input.fill('lantern')
  expect(counts(sandbox)).toEqual([0, 0, 0, 0, 0])
  await searchButton(page).click()
  await expect(group(page, 'Movies').locator('article')).toHaveCount(6)
  await expect.poll(() => counts(sandbox)).toEqual([1, 1, 1, 0, 1])
  await provider.selectOption('google-books')
  await expect(page).not.toHaveURL(/q=/)
  await expect(input).toHaveValue('lantern')
  await expect(group(page, 'Books')).toHaveCount(0)
  expect(counts(sandbox)).toEqual([1, 1, 1, 0, 1])
  await searchButton(page).click()
  await expect(group(page, 'Books').locator('article')).toHaveCount(6)
  const late = page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1/pilot/open-library/search')
  releaseBooks()
  await (await late).finished()
  await expect(group(page, 'Books').locator('article')).toHaveCount(6)
  await expect(page.getByText('Late Open Library Work')).toHaveCount(0)
  expect(counts(sandbox)).toEqual([1, 1, 1, 1, 1])
  await page.goBack()
  await page.goBack()
  await expect(provider).toHaveValue('open-library')
  await expect(group(page, 'Books')).toContainText('Late Open Library Work')
  expect(counts(sandbox)).toEqual([1, 1, 1, 1, 1])
})

test('All Discover resubmission retries old errors and reuses only fresh results', async ({ page, sandbox }) => {
  const { records } = fullApp(sandbox)
  let moviesUnavailable = true
  sandbox.apiResponses['GET /api/v1/discover/movie'] = request => {
    const query = new URL(request.url()).searchParams.get('q')
    if (query === 'lantern' && moviesUnavailable) {
      return { status: 503, json: { error: { code: 'provider_unavailable' } } }
    }
    return { json: { data: [{ ...records.movie[0], title: `Movie for ${query}` }] } }
  }
  const started = Date.now()
  await page.clock.setFixedTime(started)
  await page.goto('/discover?type=all')
  const input = page.locator('#all-query')
  const movies = group(page, 'Movies')
  async function submit(query) {
    await input.fill(query)
    await searchButton(page).click()
    await expect(page.getByText(`Results for “${query}”`, { exact: true })).toBeVisible()
  }

  await submit('lantern')
  await expect(movies).toContainText('TMDB is temporarily unavailable')
  await submit('orbit')
  await expect(movies).toContainText('Movie for orbit')
  expect(counts(sandbox)).toEqual([2, 2, 2, 2, 0])

  moviesUnavailable = false
  await page.goBack()
  await expect(movies).toContainText('TMDB is temporarily unavailable')
  await page.goForward()
  await expect(movies).toContainText('Movie for orbit')
  expect(counts(sandbox)).toEqual([2, 2, 2, 2, 0])

  await submit('lantern')
  await expect(movies).toContainText('Movie for lantern')
  expect(counts(sandbox)).toEqual([3, 2, 2, 2, 0])

  await page.clock.setFixedTime(started + 6 * 60 * 1000)
  await page.goBack()
  await expect(movies).toContainText('Movie for orbit')
  expect(counts(sandbox)).toEqual([3, 2, 2, 2, 0])
  await submit('lantern')
  await expect.poll(() => counts(sandbox)).toEqual([4, 3, 3, 3, 0])
  await expect(movies).toContainText('Movie for lantern')
})

test('All Discover reuses Open Library results without extending the provider cache lifetime', async ({ page, sandbox }) => {
  fullApp(sandbox)
  sandbox.openLibraryHarness = true
  sandbox.pilotRespond = url => ({ json: { data: openLibraryResult([{
    ...openLibraryWork, workTitle: `Work for ${url.searchParams.get('q')}`,
  }]) } })
  const started = Date.now()
  await page.clock.setFixedTime(started)
  await page.goto('/tests/ui/open-library.html?type=book')
  await expect.poll(() => sandbox.apiCalls.includes('GET /api/v1/library')).toBe(true)
  await page.locator('#open-library-query').fill('lantern')
  await searchButton(page).click()
  await expect(page.locator('.open-library-results')).toContainText('Work for lantern')
  expect(sandbox.pilotRequests).toBe(1)

  await page.clock.setFixedTime(started + 4 * 60 * 1000)
  await selectAll(page)
  const input = page.locator('#all-query')
  const books = group(page, 'Books')
  await input.fill('lantern')
  await searchButton(page).click()
  await expect(books).toContainText('Work for lantern')
  expect(sandbox.pilotRequests).toBe(1)

  await page.clock.setFixedTime(started + 6 * 60 * 1000)
  await input.fill('orbit')
  await searchButton(page).click()
  await expect(books).toContainText('Work for orbit')
  await input.fill('lantern')
  await searchButton(page).click()
  await expect(books).toContainText('Work for lantern')
  expect(sandbox.pilotSearches.map(search => search.q)).toEqual(['lantern', 'orbit', 'lantern'])
})

test('All Discover keeps Open Library cooldown and exact Edition saving scoped to Books', async ({ page, sandbox }) => {
  const { state } = fullApp(sandbox)
  sandbox.openLibraryHarness = true
  sandbox.pilotRespond = () => ({ status: 429, headers: { 'Retry-After': '60' }, json: { error: { code: 'rate_limited' } } })
  sandbox.apiResponses['POST /api/v1/library'] = request => {
    const identity = { source: 'open-library', mediaType: 'book', sourceId: openLibraryWork.selectedEdition.editionId }
    expect(request.postDataJSON()).toEqual({ media: identity })
    const item = { media: { ...identity, title: openLibraryWork.selectedEdition.title },
      userMedia: { id: '999', status: 'want-to-read', mediaKey: `open-library:book:${identity.sourceId}` } }
    state.library.unshift(item)
    return { json: { data: { added: true, item } } }
  }
  await page.clock.install()
  await page.goto('/tests/ui/open-library.html?type=all&q=lantern')
  const books = group(page, 'Books')
  await expect(books).toContainText('Too many searches')
  await expect(group(page, 'TV Shows').locator('article')).toHaveCount(6)
  await expect(books.getByRole('button', { name: 'Wait before retrying Books' })).toBeDisabled()
  await page.clock.fastForward(61_000)
  const retry = books.getByRole('button', { name: 'Retry Books' })
  await expect(retry).toBeEnabled()
  expect(counts(sandbox)).toEqual([1, 1, 1, 0, 1])
  sandbox.pilotRespond = () => ({ json: { data: openLibraryResult() } })
  await retry.click()
  const book = books.locator('.open-library-work')
  await expect(book).toHaveCount(1)
  await book.getByRole('button', { name: /^Add to Library/ }).click()
  await expect(book).toContainText('Selected edition added to Library.')
  await expect(book.getByRole('link', { name: 'Open saved edition' })).toHaveAttribute('href', `/media/book/open-library/${openLibraryWork.selectedEdition.editionId}`)
  expect(counts(sandbox)).toEqual([1, 1, 1, 0, 2])
})

test('All Discover login returns to the right media group when provider IDs overlap', async ({ page, sandbox }) => {
  const { state, records } = fullApp(sandbox, false)
  state.library = []
  sandbox.apiResponses['GET /api/v1/discover/tv'] = { json: { data: [{ ...records.tv[0], sourceId: records.movie[0].sourceId }] } }
  await page.goto('/discover?type=all&q=lantern&provider=google-books')
  const show = group(page, 'TV Shows').locator('article')
  const movie = group(page, 'Movies').locator('article').first()
  await expect(movie).toHaveAttribute('id', 'result-movie.200')
  await expect(show).toHaveAttribute('id', 'result-tv.200')
  await show.getByRole('link', { name: /^Log in to add:/ }).click()
  await page.getByLabel('Email', { exact: true }).fill(state.user.email)
  await page.getByLabel('Password', { exact: true }).fill('synthetic-password-only')
  await page.getByRole('button', { name: 'Login', exact: true }).click()
  await expect(page).toHaveURL('/discover?type=all&q=lantern&provider=google-books#result-tv.200')
  await expect(show).toBeFocused()
  await expect(movie.getByRole('button', { name: /^Add to Library/ })).toBeEnabled()
  expect(counts(sandbox)).toEqual([1, 1, 1, 1, 0])
})
