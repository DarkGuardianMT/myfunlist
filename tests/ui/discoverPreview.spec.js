import { checkLayout, expect, test } from './fixtures.js'
import { fullApp } from './fullAppFixture.js'

const endpoint = type => `GET /api/v1/discover/${type}`
const calls = (sandbox, type) => sandbox.apiCalls.filter(call => call === endpoint(type)).length
const category = (page, name) => page.getByRole('group', { name: 'Choose a discovery type' }).getByRole('button', { name, exact: true })
const matches = page => page.getByRole('list', { name: /^Preview for/ })
const submit = page => page.getByRole('button', { name: 'Search', exact: true })

test('Movies debounce preview, use the cache on submission, and keep the cinema list until search', async ({ page, sandbox }) => {
  const { records } = fullApp(sandbox, false)
  const cinemaName = 'In cinemas in the Netherlands'
  const cinemaEndpoint = 'GET /api/v1/collections/nl-cinema'
  sandbox.apiResponses[cinemaEndpoint] = { json: { data: { source: 'tmdb', region: 'NL', stale: false,
    checkedAt: new Date().toISOString(), items: [{ ...records.movie[0], rank: 1 }] } } }
  const queries = []
  sandbox.apiResponses[endpoint('movie')] = request => {
    queries.push(new URL(request.url()).searchParams.get('q'))
    return { json: { data: records.movie } }
  }
  await page.clock.install()
  await page.goto('/discover?type=movie')
  const cinema = page.getByRole('list', { name: cinemaName })
  await expect(cinema).toBeVisible()
  const input = page.getByLabel('Movie title', { exact: true })
  await input.fill('la')
  await page.clock.fastForward(500)
  expect(queries).toEqual([])
  await input.fill('lan')
  await input.fill('lantern')
  await page.clock.fastForward(500)
  await expect(matches(page).getByRole('link')).toHaveCount(5)
  await expect(matches(page).getByRole('link').first()).toHaveAttribute('href', '/media/movie/tmdb/200')
  await expect(input).toBeFocused()
  await expect(page).toHaveURL('/discover?type=movie')
  await expect(cinema).toBeVisible()
  await expect(page.getByAltText('TMDB', { exact: true })).toBeVisible()
  expect(queries).toEqual(['lantern'])
  await checkLayout(page)

  await input.clear()
  await expect(matches(page)).toHaveCount(0)
  await expect(cinema).toBeVisible()
  await input.fill('  lantern  ')
  await expect(matches(page).getByRole('link')).toHaveCount(5)
  await input.press('Enter')
  await expect(page).toHaveURL('/discover?type=movie&q=lantern')
  await expect(page.getByLabel('Movie search results').locator('article')).toHaveCount(6)
  await expect(matches(page)).toHaveCount(0)
  await expect(cinema).toHaveCount(0)
  expect(queries).toEqual(['lantern'])
  expect(sandbox.apiCalls.filter(call => call === cinemaEndpoint)).toHaveLength(1)
})

test('TV submission adopts an in-flight preview and preserves its results on return', async ({ page, sandbox }) => {
  const { records } = fullApp(sandbox)
  let release
  const first = new Promise(resolve => { release = resolve })
  sandbox.apiResponses[endpoint('tv')] = async () => {
    await first
    return { json: { data: records.tv } }
  }
  const time = Date.now()
  await page.clock.setFixedTime(time)
  await page.goto('/discover?type=tv')
  const input = page.getByLabel('TV show title', { exact: true })
  let answered
  try {
    await input.fill('series')
    await expect.poll(() => calls(sandbox, 'tv')).toBe(1)
    await expect(submit(page)).toBeEnabled()
    await submit(page).click()
    await expect(page).toHaveURL('/discover?type=tv&q=series')
    await expect(page.getByRole('status', { name: '' }).filter({ hasText: 'Searching TMDB' })).toBeVisible()
    expect(calls(sandbox, 'tv')).toBe(1)
    await category(page, 'Games').click()
    await expect(page.getByLabel('Game title', { exact: true })).toBeEmpty()
    answered = page.waitForResponse(res => new URL(res.url()).pathname === '/api/v1/discover/tv')
  } finally {
    release()
  }
  await (await answered).finished()
  await page.evaluate(() => new Promise(resolve => setTimeout(resolve, 0)))
  await page.clock.setFixedTime(time + 6 * 60_000)
  await page.goBack()
  await expect(page).toHaveURL('/discover?type=tv&q=series')
  const cards = page.getByLabel('TV show search results').locator('article')
  await expect(cards).toHaveCount(6)
  expect(calls(sandbox, 'tv')).toBe(1)

  await input.fill('another series')
  await expect(matches(page).getByRole('link')).toHaveCount(5)
  expect(calls(sandbox, 'tv')).toBe(2)
  await page.clock.setFixedTime(time + 12 * 60_000)
  await submit(page).click()
  await expect(page).toHaveURL('/discover?type=tv&q=another+series')
  await expect(cards).toHaveCount(6)
  expect(calls(sandbox, 'tv')).toBe(3)
})

test('cache-only previews in Games, Books and All never initiate provider searches', async ({ page, sandbox }) => {
  fullApp(sandbox)
  await page.clock.install()
  await page.goto('/discover?type=game')
  const game = page.getByLabel('Game title', { exact: true })
  await game.fill('lantern')
  await page.clock.fastForward(500)
  expect(calls(sandbox, 'game')).toBe(0)
  await game.press('Enter')
  await expect(page.getByLabel('Game search results').locator('article')).toHaveCount(6)
  await game.fill('saturn')
  await page.clock.fastForward(500)
  expect(calls(sandbox, 'game')).toBe(1)
  await game.press('Enter')
  await expect(page).toHaveURL('/discover?type=game&q=saturn')
  await expect(page.getByLabel('Game search results').locator('article')).toHaveCount(6)
  await game.fill('lantern')
  await expect(matches(page).getByRole('link')).toHaveCount(5)
  await game.press('Enter')
  await expect(page).toHaveURL('/discover?type=game&q=lantern')
  await expect(page.getByLabel('Game search results').locator('article')).toHaveCount(6)
  expect(calls(sandbox, 'game')).toBe(2)

  await category(page, 'All').click()
  const all = page.getByLabel('Title, author, or ISBN', { exact: true })
  await all.fill('lantern')
  await expect(matches(page).getByRole('link')).toHaveCount(5)
  await expect(matches(page).getByRole('link').first()).toHaveAttribute('href', '/media/game/rawg/400')
  await expect(page.getByRole('link', { name: 'RAWG', exact: true })).toBeVisible()
  await page.clock.fastForward(500)
  expect([calls(sandbox, 'movie'), calls(sandbox, 'tv'), calls(sandbox, 'game'), sandbox.googleRequests, sandbox.pilotRequests])
    .toEqual([0, 0, 2, 0, 0])
  await all.clear()

  await category(page, 'Books').click()
  const book = page.getByLabel('Title, author, or ISBN', { exact: true })
  await book.fill('lantern')
  await page.clock.fastForward(500)
  expect(sandbox.googleRequests).toBe(0)
  await book.press('Enter')
  await expect(page.getByLabel('Book search results').locator('article')).toHaveCount(6)
  await category(page, 'All').click()
  await all.fill('lantern')
  await expect(matches(page).getByRole('link').first()).toHaveAttribute('href', '/media/book/google-books/complete-book-1')
  await expect(page.getByAltText('Powered by Google')).toBeVisible()
  await page.clock.fastForward(500)
  expect([calls(sandbox, 'movie'), calls(sandbox, 'tv'), calls(sandbox, 'game'), sandbox.googleRequests, sandbox.pilotRequests])
    .toEqual([0, 0, 2, 1, 0])
})

test('a late movie preview cannot change TV search, and the shared preview budget allows manual submission', async ({ page, sandbox }) => {
  const { records } = fullApp(sandbox)
  let release
  const response = new Promise(resolve => { release = resolve })
  sandbox.apiResponses[endpoint('movie')] = async () => {
    await response
    return { json: { data: [{ ...records.movie[0], title: 'Late movie preview' }] } }
  }
  await page.clock.install()
  await page.goto('/discover?type=movie')
  try {
    const movie = page.getByLabel('Movie title', { exact: true })
    await movie.fill('lantern')
    await page.clock.fastForward(500)
    await expect.poll(() => calls(sandbox, 'movie')).toBe(1)
    await movie.clear()
    await category(page, 'TV Shows').click()
    const tv = page.getByLabel('TV show title', { exact: true })
    await tv.fill('saturn')
    await page.clock.fastForward(500)
    expect(calls(sandbox, 'tv')).toBe(0)
    await tv.press('Enter')
    await expect(page.getByLabel('TV show search results').locator('article')).toHaveCount(6)
    expect(calls(sandbox, 'tv')).toBe(1)
    const late = page.waitForResponse(res => new URL(res.url()).pathname === '/api/v1/discover/movie')
    release()
    await (await late).finished()
    await page.clock.fastForward(500)
    await expect(page.getByText('Late movie preview')).toHaveCount(0)
    await expect(matches(page)).toHaveCount(0)
    await expect(page).toHaveURL('/discover?type=tv&q=saturn')
  } finally {
    release()
  }
})

test('Retry-After blocks follow-up traffic and expiry waits for explicit search', async ({ page, sandbox }) => {
  fullApp(sandbox)
  const success = sandbox.apiResponses[endpoint('movie')]
  sandbox.apiResponses[endpoint('movie')] = {
    status: 429, headers: { 'Retry-After': '75' }, json: { error: { code: 'rate_limited', message: 'Too many requests.' } },
  }
  const time = Date.now()
  await page.clock.setFixedTime(time)
  await page.goto('/discover?type=movie')
  const input = page.getByLabel('Movie title', { exact: true })
  const denial = page.waitForResponse(res => res.status() === 429)
  await input.fill('lantern')
  await (await denial).finished()
  await page.evaluate(() => new Promise(resolve => setTimeout(resolve, 0)))
  await expect(matches(page)).toHaveCount(0)
  await page.clock.setFixedTime(time + 65_000)
  await input.fill('another movie')
  await input.press('Enter')
  await expect(page.getByText('Too many requests. Try again in 10 sec.')).toBeVisible()
  expect(calls(sandbox, 'movie')).toBe(1)

  await category(page, 'TV Shows').click()
  const tv = page.getByLabel('TV show title', { exact: true })
  await tv.fill('saturn')
  await page.waitForTimeout(500)
  expect(calls(sandbox, 'tv')).toBe(0)
  await page.clock.setFixedTime(time + 76_000)
  await page.waitForTimeout(500)
  expect(calls(sandbox, 'tv')).toBe(0)
  await tv.press('Enter')
  await expect(page.getByLabel('TV show search results').locator('article')).toHaveCount(6)
  expect(calls(sandbox, 'tv')).toBe(1)

  sandbox.apiResponses[endpoint('movie')] = success
  await category(page, 'Movies').click()
  await page.getByRole('button', { name: 'Retry search' }).click()
  await expect(page.getByLabel('Movie search results').locator('article')).toHaveCount(6)
  expect(calls(sandbox, 'movie')).toBe(2)
})
