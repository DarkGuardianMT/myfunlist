import { checkLayout, expect, test } from './fixtures.js'
import { fullApp } from './fullAppFixture.js'

function overview(page) {
  return page.getByRole('region', { name: 'Library statistics' })
}

function value(region, label) {
  return region.getByText(label, { exact: true }).locator('..').locator('dd')
}

test('the responsive overview covers the whole collection through filters and view changes', async ({ page, sandbox, isMobile }) => {
  fullApp(sandbox)
  await page.goto('/library')

  const statistics = overview(page)
  await expect(value(statistics, 'Total items')).toHaveText('12')
  await expect(value(statistics, 'Average rating')).toHaveText('8.5 / 10 4 rated', { useInnerText: true })
  for (const label of ['Books', 'Movies', 'TV Shows', 'Games', 'Reading', 'Want to watch', 'Watching', 'Playing']) {
    await expect(value(statistics, label)).toHaveText('3')
  }
  const totals = await statistics.innerText()
  await checkLayout(page)
  const mediaTypes = await statistics.getByRole('heading', { name: 'Media types' }).boundingBox()
  const statuses = await statistics.getByRole('heading', { name: 'Statuses' }).boundingBox()
  if (isMobile) {
    expect(statuses.y).toBeGreaterThan(mediaTypes.y + mediaTypes.height)
  } else {
    expect(statuses.x).toBeGreaterThan(mediaTypes.x + mediaTypes.width)
  }

  await page.getByRole('group', { name: 'Library media type' }).getByRole('button', { name: 'Games' }).click()
  const cards = page.locator('.library-grid > article')
  await expect(cards).toHaveCount(3)
  await expect(statistics).toHaveText(totals, { useInnerText: true })
  await page.getByLabel('Filter by status').selectOption('dropped')
  await expect(cards).toHaveCount(0)
  await expect(statistics).toHaveText(totals, { useInnerText: true })
  await page.getByLabel('Filter by status').selectOption('playing')
  await page.getByLabel('Search your Library').fill('lantern')
  await page.getByLabel('Sort by').selectOption('rating-high-low')
  await page.getByRole('button', { name: 'List', exact: true }).click()
  await expect(cards).toHaveCount(1)
  await page.getByLabel('Search your Library').fill('missing synthetic title')
  await expect(page.getByText('No items match the selected filters.')).toBeVisible()
  await expect(statistics).toHaveText(totals, { useInnerText: true })
  expect(sandbox.apiCalls.filter(call => call === 'GET /api/v1/library')).toHaveLength(1)
})

test('statistics update after tracking edits and committed removal', async ({ page, sandbox }) => {
  fullApp(sandbox)
  await page.clock.install()
  await page.goto('/library')
  const statistics = overview(page)
  await expect(value(statistics, 'Total items')).toHaveText('12')

  await page.getByRole('group', { name: 'Library media type' }).getByRole('button', { name: 'Games' }).click()
  const card = page.locator('.library-grid > article').filter({ hasText: 'The Lantern Atlas' })
  await card.getByLabel('Play status for The Lantern Atlas').selectOption('dropped')
  await expect(value(statistics, 'Dropped')).toHaveText('1')
  await expect(value(statistics, 'Playing')).toHaveText('2')
  await card.getByLabel('Edit personal rating for The Lantern Atlas', { exact: true }).click()
  await card.getByRole('combobox', { name: 'Personal rating for The Lantern Atlas', exact: true }).selectOption('9.5')
  await expect(value(statistics, 'Average rating')).toHaveText('8.8 / 10 4 rated', { useInnerText: true })

  await card.getByLabel('Manage The Lantern Atlas', { exact: true }).click()
  const remove = card.getByRole('button', { name: 'Remove The Lantern Atlas from Library' })
  await remove.click()
  await expect(card).toHaveCount(0)
  await expect(value(statistics, 'Total items')).toHaveText('12')
  await page.getByRole('button', { name: 'Undo removal of The Lantern Atlas' }).click()
  await expect(card).toBeVisible()
  await expect(value(statistics, 'Total items')).toHaveText('12')
  await remove.click()
  await expect(card).toHaveCount(0)
  await page.clock.fastForward(8000)
  await expect(value(statistics, 'Total items')).toHaveText('11')
  await expect(value(statistics, 'Games')).toHaveText('2')
  await expect(statistics.getByText('Dropped', { exact: true })).toHaveCount(0)
  await expect(value(statistics, 'Average rating')).toHaveText('8.5 / 10 3 rated', { useInnerText: true })
})

test('a failed Library load stays distinct from a genuinely empty collection', async ({ page, sandbox }) => {
  const { state } = fullApp(sandbox)
  state.library = []
  const emptyLibrary = sandbox.apiResponses['GET /api/v1/library']
  sandbox.apiResponses['GET /api/v1/library'] = {
    status: 503,
    json: { error: { code: 'unavailable', message: 'Synthetic Library failure.' } },
  }
  await page.goto('/library')
  await expect(page.getByText(/Your Library could not be loaded/)).toBeVisible()
  const statistics = overview(page)
  await expect(statistics).toHaveCount(0)

  sandbox.apiResponses['GET /api/v1/library'] = emptyLibrary
  await page.getByRole('button', { name: 'Try again' }).click()
  await expect(value(statistics, 'Total items')).toHaveText('0')
  await expect(value(statistics, 'Average rating')).toHaveText('No ratings yet')
  await expect(statistics.getByRole('heading', { level: 3 })).toHaveCount(0)
  await expect(page.getByText('Your Library is empty.')).toBeVisible()
  await expect(page.getByRole('link', { name: 'Discover media to add' })).toBeVisible()
})

test('logout clears the overview and the next account sees only its own collection', async ({ page, sandbox, isMobile }) => {
  const { state } = fullApp(sandbox)
  const accountA = state.user.id
  const accountB = '84'
  const nextLibrary = Promise.withResolvers()
  const requestedAccounts = []
  sandbox.apiResponses['GET /api/v1/library'] = request => {
    const accountId = request.headers()['x-account-id']
    requestedAccounts.push(accountId)
    expect(accountId).toBe(state.user.id)
    return accountId === accountA ? { json: { data: state.library } } : nextLibrary.promise
  }

  await page.goto('/library')
  const statistics = overview(page)
  await expect(value(statistics, 'Total items')).toHaveText('12')
  const header = page.getByRole('banner')
  await header.getByLabel('Account menu').click()
  await header.getByRole('button', { name: 'Logout', exact: true }).click()
  await expect(page).toHaveURL(/\/$/)
  const navigation = page.getByRole('navigation', { name: isMobile ? 'Mobile navigation' : 'Main navigation' })
  await navigation.getByRole('link', { name: 'Library', exact: true }).click()
  await expect(page.getByText('Log in or register to view your account Library.')).toBeVisible()
  await expect(statistics).toHaveCount(0)

  state.user = { ...state.user, id: accountB, email: 'second@example.test' }
  await page.getByRole('main').getByRole('link', { name: 'Login', exact: true }).click()
  await page.getByLabel('Email', { exact: true }).fill(state.user.email)
  await page.getByLabel('Password', { exact: true }).fill('synthetic-password-only')
  await page.getByRole('button', { name: 'Login', exact: true }).click()
  await expect(page.getByText('Loading your Library…')).toBeVisible()
  await expect(statistics).toHaveCount(0)
  const [book] = state.library
  nextLibrary.resolve({ json: { data: [{ ...book, userMedia: { ...book.userMedia, rating: null } }] } })
  await expect(value(statistics, 'Total items')).toHaveText('1')
  await expect(value(statistics, 'Books')).toHaveText('1')
  await expect(value(statistics, 'Movies')).toHaveText('0')
  await expect(value(statistics, 'Average rating')).toHaveText('No ratings yet')
  expect(requestedAccounts).toEqual([accountA, accountB])
})
