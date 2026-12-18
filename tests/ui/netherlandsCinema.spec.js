import { checkLayout, expect, test } from './fixtures.js'
import { fullApp } from './fullAppFixture.js'

const endpoint = 'GET /api/v1/collections/nl-cinema'
const title = 'In cinemas in the Netherlands'
const response = data => ({ json: { data } })
const calls = (sandbox, key) => sandbox.apiCalls.filter(call => call === key)

function showCinema(sandbox, movies, options = {}) {
  const items = movies.map((movie, index) => ({ ...movie, rank: index + 1 }))
  sandbox.apiResponses[endpoint] = response({ source: 'tmdb', region: 'NL', items, stale: false,
    checkedAt: new Date().toISOString(), ...options })
  return items
}

test('Home shares three previews with the idle ranked Movies list and preserves submitted search', async ({ page, sandbox }) => {
  const { records } = fullApp(sandbox, false)
  const extra = Array.from({ length: 4 }, (_, index) => ({ ...records.movie.at(-1), sourceId: String(451 + index) }))
  const items = showCinema(sandbox, [...records.movie, ...extra])
  await page.goto('/')
  const preview = page.getByRole('list', { name: title })
  await expect(preview.getByRole('listitem')).toHaveCount(3)
  await expect(preview.getByRole('link', { name: records.movie[0].title, exact: true })).toHaveAttribute('href', '/media/movie/tmdb/200')
  await expect(preview.getByRole('button')).toHaveCount(0)
  await expect(page.getByRole('link', { name: 'See all' })).toBeVisible()
  await expect(page.getByRole('region', { name: 'Data credits' })).toHaveCount(1)
  expect(calls(sandbox, 'GET /api/v1/library')).toHaveLength(0)
  await checkLayout(page)
  await page.getByRole('link', { name: 'See all' }).click()
  await expect(page).toHaveURL('/discover?type=movie')
  const list = page.getByRole('list', { name: title })
  await expect(list.getByRole('listitem')).toHaveCount(10)
  expect(await list.getByRole('listitem').evaluateAll(cards => cards.map(card => card.value))).toEqual(items.map(item => item.rank))
  await expect(page.getByText('Filter returned results')).toHaveCount(0)
  await expect(page.getByRole('region', { name: 'Data credits' })).toHaveCount(1)
  expect(calls(sandbox, endpoint)).toHaveLength(1)
  await checkLayout(page)

  const input = page.getByLabel('Movie title', { exact: true })
  await input.fill('orbit')
  await expect(list).toBeVisible()
  const card = page.locator('#result-204')
  const details = card.getByRole('link', { name: records.movie[4].title, exact: true })
  await details.scrollIntoViewIfNeeded()
  const scrollY = await page.evaluate(() => scrollY)
  await details.click()
  await expect(page).toHaveURL('/media/movie/tmdb/204')
  await page.getByRole('link', { name: '← Back to Discover' }).click()
  await expect(input).toHaveValue('orbit')
  await expect.poll(() => page.evaluate(() => scrollY)).toBe(scrollY)

  await page.getByRole('button', { name: 'Search', exact: true }).click()
  await expect(page.getByText('TMDB search results')).toBeVisible()
  await expect(list).toHaveCount(0)
  await expect(page.getByText('Filter returned results')).toBeVisible()
  await input.clear()
  await expect(page.locator('.media-grid article')).toHaveCount(6)
  await expect(list).toHaveCount(0)
  await page.getByRole('button', { name: 'TV Shows', exact: true }).click()
  await expect(page.getByRole('heading', { name: 'Discover TV shows' })).toBeVisible()
  await expect(list).toHaveCount(0)
  expect(calls(sandbox, endpoint)).toHaveLength(1)
})

test('Cinema login returns to the card and Library state stays account scoped', async ({ page, sandbox }) => {
  const { state, records } = fullApp(sandbox, false)
  showCinema(sandbox, records.movie)
  state.library = []
  await page.goto('/discover?type=movie')
  const card = page.locator('#result-204')
  const login = async () => {
    await card.getByRole('link', { name: /^Log in to add:/ }).click()
    await page.getByLabel('Email', { exact: true }).fill(state.user.email)
    await page.getByLabel('Password', { exact: true }).fill('synthetic-password-only')
    await page.getByRole('button', { name: 'Login', exact: true }).click()
    await expect(page).toHaveURL('/discover?type=movie#result-204')
    await expect(card).toBeFocused()
  }
  const originalAdd = sandbox.apiResponses['POST /api/v1/library']
  let releaseAdd
  const completion = new Promise(resolve => { releaseAdd = resolve })
  sandbox.apiResponses['POST /api/v1/library'] = async request => {
    expect(request.postDataJSON()).toEqual({ media: { source: 'tmdb', mediaType: 'movie', sourceId: '204' } })
    await completion
    return originalAdd(request)
  }
  const search = page.getByLabel('Movie title', { exact: true })
  await search.fill('unfinished draft')
  await login()
  await expect(search).toHaveValue('unfinished draft')
  expect(calls(sandbox, 'POST /api/v1/library')).toHaveLength(0)
  const add = card.getByRole('button', { name: /^(Add to Library|Adding)/ })
  await add.evaluate(button => { button.click(); button.click() })
  try {
    await expect(add).toBeDisabled()
    await expect(add).toContainText('Adding')
    await expect.poll(() => calls(sandbox, 'POST /api/v1/library').length).toBe(1)
  } finally {
    releaseAdd()
  }
  await expect(card.getByRole('button', { name: /^In Library:/ })).toBeVisible()

  await page.getByLabel('Account menu', { exact: true }).click()
  await page.getByRole('button', { name: 'Logout', exact: true }).click()
  await expect(page).toHaveURL('/')
  state.user = { ...state.user, id: '102', email: 'another@example.test' }
  state.library = []
  await page.getByRole('link', { name: 'See all' }).click()
  await login()
  await expect(add).toBeEnabled()
  await expect(page.getByText(/was added to your Library/)).toHaveCount(0)
  expect(calls(sandbox, endpoint)).toHaveLength(1)
  expect(calls(sandbox, 'POST /api/v1/library')).toHaveLength(1)
})

test('Stale cinema list survives Library failure and focuses the heading for a missing movie', async ({ page, sandbox }) => {
  const { records } = fullApp(sandbox, false)
  const started = Date.now()
  await page.clock.setFixedTime(started)
  showCinema(sandbox, records.movie)
  await page.goto('/discover?type=movie')
  await page.locator('#result-204').getByRole('link', { name: /^Log in to add:/ }).click()
  await page.clock.setFixedTime(started + 6 * 60000)
  showCinema(sandbox, records.movie.slice(0, 3), { stale: true, checkedAt: new Date(Date.now() - 25 * 3600000).toISOString() })
  sandbox.apiResponses['GET /api/v1/library'] = { status: 503, json: { error: { code: 'service_unavailable' } } }
  await page.getByLabel('Email', { exact: true }).fill('reader@example.test')
  await page.getByLabel('Password', { exact: true }).fill('synthetic-password-only')
  await page.getByRole('button', { name: 'Login', exact: true }).click()
  await expect(page).toHaveURL('/discover?type=movie#result-204')
  await expect(page.getByRole('heading', { name: title })).toBeFocused()
  await expect(page.getByText('Update delayed', { exact: false })).toBeVisible()
  await expect(page.getByRole('list', { name: title }).getByRole('listitem')).toHaveCount(3)
  await expect(page.getByRole('link', { name: 'Open film details' })).toHaveAttribute('href', '/media/movie/tmdb/204')
  await expect(page.getByRole('button', { name: 'Try again' })).toBeVisible()
  await expect(page.locator('#result-200 button')).toBeDisabled()
  expect(calls(sandbox, endpoint)).toHaveLength(2)
  await page.reload()
  await expect(page.getByRole('heading', { name: title })).toBeFocused()
})

test('Collection outage leaves Home search and Discover available', async ({ page, sandbox }) => {
  fullApp(sandbox, false)
  sandbox.apiResponses[endpoint] = { status: 503, json: { error: { code: 'collection_unavailable' } } }
  await page.goto('/')
  await expect.poll(() => calls(sandbox, endpoint).length).toBe(1)
  await expect(page.getByRole('list', { name: title })).toHaveCount(0)
  await page.getByRole('link', { name: 'Discover media' }).click()
  await expect(page.getByText('Enter a title to find movies.')).toBeVisible()
  await page.getByLabel('Movie title', { exact: true }).fill('orbit')
  await page.getByRole('button', { name: 'Search', exact: true }).click()
  await expect(page.getByText('TMDB search results')).toBeVisible()
})
