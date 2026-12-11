import { capture, expect, test } from './fixtures.js'
import { fullApp } from './fullAppFixture.js'

const button = (page, name) => page.getByRole('button', { name, exact: true })
const link = (page, name) => page.getByRole('main').getByRole('link', { name, exact: true })
const writes = sandbox => sandbox.apiCalls.filter(call => call === 'POST /api/v1/library')
const returnUrl = (page, path) => new URL(path, page.url()).searchParams.get('returnTo')

async function submitAuth(page, name, email = 'reader@example.test') {
  await page.getByLabel('Email', { exact: true }).fill(email)
  await page.getByLabel('Password', { exact: true }).fill('synthetic-password-only')
  await button(page, name).click()
}

for (const type of ['book', 'movie', 'tv', 'game']) {
  test(`Guest Add returns to the selected ${type} result with its search and draft`, async ({ page, sandbox }, info) => {
    const { state, records } = fullApp(sandbox, false)
    state.library = []
    const item = records[type][4]
    const provider = type === 'book' ? '&provider=google-books&lang=en'
      : type === 'game' ? '&resultPlatform=PC' : '&resultYear=2025'
    await page.goto(`/discover?type=${type}&q=orbit${provider}`)
    const card = page.locator(`#result-${item.sourceId}`)
    const search = page.locator(`#${type}-query`)
    await expect(card).toBeVisible()
    await search.fill('unfinished draft')
    const add = card.getByRole('link', { name: /^Log in to add:/ })
    const target = returnUrl(page, await add.getAttribute('href'))
    expect(target).toContain(`#result-${item.sourceId}`)
    const previousSearches = sandbox.apiCalls.filter(call => call.startsWith('GET /api/v1/discover/')).length
    const previousGoogle = sandbox.googleRequests
    await add.click()
    await expect(page.getByRole('heading', { name: 'Login', exact: true })).toBeFocused()
    if (type === 'book' && info.project.name === 'mobile') {
      await capture(page, info, 'after-mobile-discover-login', page.locator('.auth-page'))
    }
    await submitAuth(page, 'Login')
    await expect(page).toHaveURL(target)
    await expect(card).toBeFocused()
    await expect(card).toBeInViewport()
    await expect(search).toHaveValue('unfinished draft')
    if (type === 'book') {
      await expect(page.getByLabel('Book catalogue')).toHaveValue('google-books')
      await expect(page.locator('#book-search-language')).toHaveValue('en')
    }
    expect(sandbox.apiCalls.filter(call => call.startsWith('GET /api/v1/discover/'))).toHaveLength(previousSearches)
    expect(sandbox.googleRequests).toBe(previousGoogle)
    expect(writes(sandbox)).toHaveLength(0)
    await card.getByRole('button', { name: /^Add to Library:/ }).click()
    await expect(card.getByRole('button', { name: /^In Library:/ })).toBeVisible()
    expect(writes(sandbox)).toHaveLength(1)
  })
}

test('Guest Add focus gives way to the latest Discover scroll position after opening another result', async ({ page, sandbox }, info) => {
  const { state, records } = fullApp(sandbox, false)
  state.library = []
  const [first, , , , later] = records.book
  await page.goto('/discover?type=book&provider=google-books&q=orbit&lang=en')
  const draft = page.locator('#book-query')
  const firstCard = page.locator(`#result-${first.sourceId}`)
  const add = firstCard.getByRole('link', { name: /^Log in to add:/ })
  const target = returnUrl(page, await add.getAttribute('href'))
  await draft.fill('unfinished draft')
  await add.click()
  await submitAuth(page, 'Login')
  await expect(page).toHaveURL(target)
  await expect(firstCard).toBeFocused()
  await expect(firstCard).toBeInViewport()
  const scrollY = () => page.evaluate(() => window.scrollY)
  const initialScroll = await scrollY()

  const detail = `/media/book/google-books/${later.sourceId}`
  const detailsLink = page.locator(`#result-${later.sourceId} h3 a`)
  await detailsLink.scrollIntoViewIfNeeded()
  const latestScroll = await scrollY()
  if (info.project.name === 'mobile') expect(latestScroll).toBeGreaterThan(initialScroll + 100)
  await detailsLink.click()
  await expect(page).toHaveURL(detail)
  await link(page, '← Back to Discover').click()
  await expect(page).toHaveURL(target)
  await expect(draft).toHaveValue('unfinished draft')
  await expect.poll(scrollY).toBe(latestScroll)
  await expect(firstCard).not.toBeFocused()

  await detailsLink.click()
  await expect(page).toHaveURL(detail)
  await page.goBack()
  await expect(page).toHaveURL(target)
  await expect.poll(scrollY).toBe(latestScroll)
  await page.goForward()
  await expect(page).toHaveURL(detail)
  await page.goBack()
  await expect(page).toHaveURL(target)
  await expect.poll(scrollY).toBe(latestScroll)
  await expect(page.getByLabel('Book catalogue')).toHaveValue('google-books')
  await expect(page.locator('#book-search-language')).toHaveValue('en')
  await expect(draft).toHaveValue('unfinished draft')
  expect(sandbox.googleRequests).toBe(1)
  expect(writes(sandbox)).toHaveLength(0)
})

test('Detail return survives auth switching, refresh, validation errors and retry', async ({ page, sandbox }) => {
  const { state, records } = fullApp(sandbox, false)
  state.library = []
  const book = records.book[0]
  const detail = `/media/book/google-books/${book.sourceId}`
  const validRegister = sandbox.apiResponses['POST /api/v1/auth/register']
  sandbox.apiResponses['POST /api/v1/auth/login'] = {
    status: 401, json: { error: { code: 'invalid_credentials', message: 'Synthetic login rejected.' } },
  }
  sandbox.apiResponses['POST /api/v1/auth/register'] = {
    status: 422, json: { error: { code: 'validation_error', message: 'Check the fields.', fields: { email: 'Synthetic email rejected.' } } },
  }
  await page.goto(detail)
  await link(page, 'Log in to add to Library').click()
  await submitAuth(page, 'Login')
  await expect(page.locator('#login-error')).toHaveText('Synthetic login rejected.')
  expect(returnUrl(page, page.url())).toBe(detail)
  await link(page, 'Register').click()
  expect(returnUrl(page, page.url())).toBe(detail)
  await page.reload()
  await submitAuth(page, 'Register')
  await expect(page.locator('#register-error')).toHaveText('Synthetic email rejected.')
  expect(returnUrl(page, page.url())).toBe(detail)
  await link(page, 'Login').click()
  expect(returnUrl(page, page.url())).toBe(detail)
  await link(page, 'Register').click()
  sandbox.apiResponses['POST /api/v1/auth/register'] = validRegister
  await submitAuth(page, 'Register')
  await expect(page).toHaveURL(detail)
  await expect(page.getByRole('button', { name: /^Add to Library:/ })).toBeEnabled()
  expect(writes(sandbox)).toHaveLength(0)
})

test('an in-app Login retry returns to the public detail and retains Discover Back', async ({ page, sandbox }) => {
  const { state, records } = fullApp(sandbox, false)
  state.library = []
  const good = sandbox.apiResponses['POST /api/v1/auth/login']
  sandbox.apiResponses['POST /api/v1/auth/login'] = {
    status: 401, json: { error: { code: 'invalid_credentials', message: 'Try the synthetic password again.' } },
  }
  const context = '/discover?type=movie&q=orbit&resultYear=2025'
  await page.goto(context)
  const detail = `/media/movie/tmdb/${records.movie[0].sourceId}`
  await page.locator(`a[href="${detail}"]`).last().click()
  await link(page, 'Log in to add to Library').click()
  await submitAuth(page, 'Login')
  await expect(page.locator('#login-error')).toHaveText('Try the synthetic password again.')
  sandbox.apiResponses['POST /api/v1/auth/login'] = good
  await button(page, 'Login').click()
  await expect(page).toHaveURL(detail)
  await link(page, '← Back to Discover').click()
  await expect(page).toHaveURL(context)
  await expect(page.locator('#movie-query')).toHaveValue('orbit')
  expect(sandbox.apiCalls.filter(call => call === 'GET /api/v1/discover/movie')).toHaveLength(1)
  expect(writes(sandbox)).toHaveLength(0)
})

test('direct and invalid auth targets fall back to Library', async ({ page, sandbox }) => {
  const { state } = fullApp(sandbox, false)
  const invalid = ['/login', '//example.test/library', '/%252flibrary', '/lists/1', '/discover?provider=open-library']
  for (const candidate of invalid) {
    await page.goto(`/login?returnTo=${encodeURIComponent(candidate)}`)
    await expect(link(page, 'Register')).toHaveAttribute('href', '/register')
  }
  await submitAuth(page, 'Login')
  await expect(page).toHaveURL('/library')
  state.authenticated = false
  await page.goto('/register')
  await submitAuth(page, 'Register')
  await expect(page).toHaveURL('/library')
})

test('a refreshed auth page rebuilds the public Discover target from the URL', async ({ page, sandbox }) => {
  const { state, records } = fullApp(sandbox, false)
  state.library = []
  const id = records.book[0].sourceId
  const target = `/discover?type=book&provider=google-books&q=orbit&lang=en#result-${id}`
  await page.goto(`/register?returnTo=${encodeURIComponent(target)}`)
  await page.reload()
  await submitAuth(page, 'Register')
  await expect(page).toHaveURL(target)
  await expect(page.locator(`#result-${id}`)).toBeFocused()
  await expect(page.locator('#book-query')).toHaveValue('orbit')
  expect(sandbox.googleRequests).toBe(1)
  expect(writes(sandbox)).toHaveLength(0)
})

test('restored session, logout and return on a second account keep private state isolated', async ({ page, sandbox }) => {
  const { state, records } = fullApp(sandbox)
  const previous = state.user.id
  const media = records.book[0]
  const detail = `/media/book/google-books/${media.sourceId}`
  const authHeader = page.getByRole('banner')
  sandbox.apiResponses['POST /api/v1/auth/login'] = () => {
    state.user = { ...state.user, id: '84', email: 'second@example.test' }
    state.authenticated = true
    return { json: { data: { user: state.user } } }
  }
  await page.goto('/lists/1')
  await expect(page.getByRole('heading', { name: 'For a rainy Sunday' })).toBeVisible()
  await page.locator(`a[href="${detail}"]`).last().click()
  await expect(link(page, '← Back to List')).toBeVisible()
  await authHeader.getByLabel('Account menu').click()
  await authHeader.getByRole('link', { name: 'Account settings' }).click()
  await expect(page.getByText('reader@example.test', { exact: true })).toBeVisible()
  await page.locator('.profile-logout').click()
  await expect(page).toHaveURL('/')
  state.library = []
  state.lists = []
  await page.goBack()
  await page.goBack()
  await expect(page).toHaveURL(detail)
  await expect(link(page, '← Back to List')).toHaveCount(0)
  await link(page, 'Log in to add to Library').click()
  await submitAuth(page, 'Login', 'second@example.test')
  await expect(page).toHaveURL(detail)
  await expect(page.getByRole('button', { name: /^Add to Library:/ })).toBeEnabled()
  await expect(link(page, '← Back to List')).toHaveCount(0)
  await expect(page.getByText('For a rainy Sunday', { exact: true })).toHaveCount(0)
  expect(state.user.id).not.toBe(previous)
  expect(writes(sandbox)).toHaveLength(0)
})
