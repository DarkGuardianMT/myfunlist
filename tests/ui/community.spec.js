import { capture, checkLayout, expect, test } from './fixtures.js'
import { fullApp } from './fullAppFixture.js'

const endpoint = 'GET /api/v1/community'
const enabled = process.env.MYFUNLIST_UI_TEST_TIER_LISTS === 'true'
const ok = data => ({ json: { data } })
const pageOf = (items, nextPage = null, tierListsEnabled = enabled) => ok({ items, nextPage, tierListsEnabled })
const image = (title, mediaType, source, path) => ({
  title, mediaType, source, artworkImage: `https://ui-fixtures.invalid/${path}`,
})
const owner = { username: 'rowan_ellis', displayName: 'Rowan Ellis' }
const person = { ...owner, biography: 'I collect books, movies and the occasional impossible world.',
  avatarUrl: null, counts: { lists: 1, 'tier-lists': 1 } }
const first = {
  title: 'Stories for the long way home', description: 'Quiet worlds and journeys off the map.', owner,
  shareToken: 'a'.repeat(64), itemCount: 6, tierColors: [],
  artwork: [
    image('The Lantern Atlas', 'book', 'google-books', 'complete-book-0.jpg'),
    image('Small Hours', 'movie', 'tmdb', 'complete-movie-1.jpg'),
    image('The Quiet Orbit', 'game', 'rawg', 'complete-game-3.jpg'),
  ],
}
const second = { ...first, title: 'Screen adventures', description: 'A rainy day watchlist.', shareToken: 'b'.repeat(64),
  artwork: [image('The Quiet Orbit', 'tv', 'tmdb', 'complete-tv-3.jpg'), image('The Lantern Atlas', 'movie', 'tmdb', 'complete-movie-0.jpg')] }
const last = { ...first, title: 'The next collection', shareToken: 'c'.repeat(64), artwork: [] }
const tier = { ...first, title: 'The worlds worth revisiting', description: 'Ranked places, plus a few I have yet to explore.',
  shareToken: 'd'.repeat(64), itemCount: 3, tierColors: ['Lime', 'Amber', 'Teal'],
  artwork: [image('The Lantern Atlas', 'book', 'google-books', 'complete-book-0.jpg'),
    image('A fictional zine', 'book', 'custom', 'complete-book-3.jpg')] }

test('Guest browses lists and people with URL-backed search, filters and paging', async ({ page, context, sandbox }, info) => {
  fullApp(sandbox, false)
  await context.addCookies([{ name: 'synthetic-community-cookie', value: 'ignored', url: 'http://127.0.0.1:4179' }])
  const calls = []
  sandbox.apiResponses[endpoint] = request => {
    expect(request.headers().cookie).toBeUndefined()
    const query = Object.fromEntries(new URL(request.url()).searchParams)
    calls.push(query)
    if (query.kind === 'people') return pageOf([person])
    if (query.kind === 'tier-lists') return pageOf([tier])
    if (query.page === '2') return pageOf([last])
    if (query.media === 'game') return pageOf([])
    if (query.q === 'unknown') return pageOf([])
    if (query.q) return pageOf([first], 2)
    return pageOf([first, second, { ...last, title: 'Unpictured adventures' }], 2)
  }
  sandbox.apiResponses['GET /api/v1/public-profiles/rowan_ellis'] = ok({
    profile: person, counts: person.counts, items: [first], nextCursor: null, tierListsEnabled: enabled,
  })
  sandbox.apiResponses['GET /api/v1/shared/lists'] = request => {
    expect(request.headers()['x-list-share-token']).toBe(first.shareToken)
    return ok({ ...first, items: first.artwork, visibility: 'public' })
  }
  const nav = page.getByRole('navigation', { name: info.project.name === 'mobile' ? 'Mobile navigation' : 'Main navigation' })
  await page.goto('/')
  await nav.getByRole('link', { name: 'Community' }).click()
  await expect(page).toHaveURL('/community')
  await expect(nav.getByRole('link', { name: 'Community' })).toHaveAttribute('aria-current', 'page')
  const heading = page.getByRole('heading', { name: 'Community', exact: true })
  await expect(heading).toBeVisible()
  const customTab = page.getByRole('tab', { name: 'Custom Lists' })
  await expect(customTab).toHaveAttribute('aria-selected', 'true')
  await expect(page.getByRole('heading', { name: first.title })).toBeVisible()
  await expect(page.getByRole('heading', { name: second.title })).toBeVisible()
  await expect(page.getByText('No artwork')).toBeVisible()
  await checkLayout(page)
  await capture(page, info, 'community-light', heading)

  await page.getByRole('button', { name: 'Switch to dark mode' }).filter({ visible: true }).click()
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark')
  await checkLayout(page)
  await capture(page, info, 'community-dark', page.getByRole('heading', { name: first.title }))
  const personTab = page.getByRole('tab', { name: 'People' })
  const search = page.getByRole('searchbox', { name: 'Search Community' })
  await search.fill('Rowan & friends')
  expect(calls).toHaveLength(1)
  await search.press('Enter')
  await expect(page).toHaveURL('/community?q=Rowan+%26+friends')
  await expect(page.getByLabel('Sort by')).toHaveValue('relevance')
  await expect(page.getByRole('heading', { name: second.title })).toHaveCount(0)
  await page.getByLabel('Media type').selectOption('book')
  await page.getByLabel('Sort by').selectOption('name')
  await page.getByRole('link', { name: 'Next', exact: true }).click()
  await expect(page).toHaveURL('/community?q=Rowan+%26+friends&media=book&sort=name&page=2')
  await expect(page.getByRole('heading', { name: last.title })).toBeVisible()
  expect(calls.at(-1)).toMatchObject({ q: 'Rowan & friends', media: 'book', sort: 'name', page: '2' })
  await page.reload()
  await expect(page.getByRole('heading', { name: last.title })).toBeVisible()
  await expect(search).toHaveValue('Rowan & friends')
  await page.goBack()
  await expect(page.getByRole('heading', { name: first.title })).toBeVisible()
  await page.goForward()
  await expect(page.getByRole('heading', { name: last.title })).toBeVisible()
  await expect(page.getByRole('link', { name: 'Previous', exact: true })).toBeVisible()
  await page.getByLabel('Media type').selectOption('game')
  await expect(page).toHaveURL('/community?q=Rowan+%26+friends&media=game&sort=name')
  await expect(page.getByText('No lists match the selected media filter.')).toBeVisible()
  await page.getByLabel('Media type').selectOption('book')
  const tierTab = page.getByRole('tab', { name: 'Tier Lists' })
  if (enabled) {
    await customTab.focus()
    await customTab.press('ArrowRight')
    await expect(tierTab).toBeFocused()
    await tierTab.press('Enter')
    await expect(tierTab).toHaveAttribute('aria-selected', 'true')
    await expect(page.getByRole('heading', { name: tier.title })).toBeVisible()
    await expect(page.getByText('Tier List · 3 items')).toBeVisible()
    await expect(page.locator('.public-list-tiers span')).toHaveCount(3)
    expect(calls.at(-1)).toMatchObject({ kind: 'tier-lists', q: 'Rowan & friends', media: 'book', page: '1' })
    await page.getByRole('button', { name: 'Switch to dark mode' }).filter({ visible: true }).click()
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark')
    await capture(page, info, 'community-tier-dark', page.getByRole('heading', { name: tier.title }))
  } else {
    await expect(tierTab).toHaveCount(0)
  }

  await personTab.click()
  await expect(personTab).toHaveAttribute('aria-selected', 'true')
  await expect(search).toHaveValue('Rowan & friends')
  await expect(page.getByLabel('Media type')).toHaveCount(0)
  await expect(page.getByText('@rowan_ellis')).toBeVisible()
  await expect(page.locator('.public-profile-avatar')).toHaveText('RE')
  await expect(page.getByText('1 Public Custom List', { exact: true })).toBeVisible()
  await expect(page.getByText('1 Public Tier List', { exact: true })).toHaveCount(enabled ? 1 : 0)
  await checkLayout(page)
  await capture(page, info, 'community-people', page.getByRole('heading', { name: owner.displayName }))
  await page.getByRole('link', { name: /Rowan Ellis/ }).click()
  await expect(page).toHaveURL('/u/rowan_ellis')
  await expect(page.getByRole('heading', { name: 'Rowan Ellis', exact: true })).toBeVisible()
  await page.goBack()
  await customTab.click()
  const card = page.getByRole('link', { name: /Stories for the long way home/ })
  const ownerLink = page.getByRole('link', { name: 'Rowan Ellis', exact: true })
  await expect(card).toHaveAttribute('href', '/shared/lists#' + first.shareToken)
  await expect(ownerLink).toHaveAttribute('href', '/u/rowan_ellis')
  await expect(card.getByRole('link')).toHaveCount(0)
  await ownerLink.click()
  await expect(page).toHaveURL('/u/rowan_ellis')
  await page.goBack()
  await card.click()
  await expect(page).toHaveURL('/shared/lists#' + first.shareToken)
  await expect(page.getByRole('heading', { name: first.title, exact: true })).toBeVisible()
  await page.goBack()
  await search.fill('unknown')
  await page.getByRole('button', { name: 'Search', exact: true }).click()
  await expect(page.getByText('No results match your search.')).toBeVisible()
  await page.getByRole('button', { name: 'Clear search' }).click()
  await expect(search).toHaveValue('')
  await expect(search).toBeFocused()
  await expect(page.getByRole('heading', { name: second.title })).toBeVisible()
})

test('Direct route handles failure, manual retry and outdated results', async ({ page, sandbox }) => {
  fullApp(sandbox)
  let release
  const held = new Promise(resolve => { release = resolve })
  let step = 0
  sandbox.apiResponses[endpoint] = async request => {
    const query = new URL(request.url()).searchParams
    step++
    if (step === 1) return { status: 503, json: { error: { code: 'service_unavailable', message: 'Unavailable.' } } }
    if (step === 2) return { status: 429, headers: { 'Retry-After': '8' },
      json: { error: { code: 'rate_limited', message: 'Slow down.' } } }
    if (query.get('kind') === 'people') return pageOf([person])
    if (query.get('q') === 'old') {
      await held
      return pageOf([last])
    }
    return pageOf([])
  }
  await page.goto('/community?q=old&media=tv&sort=updated')
  await expect(page.getByRole('searchbox')).toHaveValue('old')
  await expect(page.getByLabel('Media type')).toHaveValue('tv')
  await expect(page.getByLabel('Sort by')).toHaveValue('updated')
  const results = page.getByRole('tabpanel', { name: 'Custom Lists' })
  await expect(results.getByRole('alert')).toContainText('Could not load Community results')
  expect(step).toBe(1)
  const retry = page.getByRole('button', { name: 'Retry' })
  await retry.click()
  await expect(results.getByRole('alert')).toContainText('Try again in 8 seconds')
  expect(step).toBe(2)
  try {
    await retry.click()
    await expect(results.getByRole('status')).toContainText('Loading custom lists')
    await expect.poll(() => step).toBe(3)
    await page.getByRole('tab', { name: 'People' }).click()
    await expect(page.getByRole('heading', { name: owner.displayName })).toBeVisible()
    const delayed = page.waitForResponse(response => {
      const { pathname, searchParams } = new URL(response.url())
      return pathname === '/api/v1/community' && searchParams.get('kind') === 'lists'
    })
    release()
    await delayed
    await expect(page.getByRole('heading', { name: owner.displayName })).toBeVisible()
    await expect(page.getByRole('heading', { name: last.title })).toHaveCount(0)
  } finally {
    release()
  }
})

test('A direct Tier Lists URL falls back when a feature gate is disabled', async ({ page, sandbox }) => {
  fullApp(sandbox, false)
  const kinds = []
  sandbox.apiResponses[endpoint] = request => {
    const kind = new URL(request.url()).searchParams.get('kind')
    kinds.push(kind)
    return kind === 'tier-lists'
      ? { status: 404, json: { error: { code: 'community_kind_unavailable', message: 'Unavailable.' } } }
      : pageOf([], null, false)
  }
  await page.goto('/community?kind=tier-lists&page=2')
  await expect(page).toHaveURL('/community')
  await expect(page.getByRole('tab', { name: 'Tier Lists' })).toHaveCount(0)
  await expect(page.getByText('There are no public custom lists yet.')).toBeVisible()
  expect(kinds).toEqual(enabled ? ['tier-lists', 'lists'] : ['lists'])
})
