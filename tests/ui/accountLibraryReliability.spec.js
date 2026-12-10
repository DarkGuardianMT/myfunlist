import { test, expect } from './fixtures.js'
import { fullApp } from './fullAppFixture.js'

test('login navigates while Library is pending and a Library failure can be retried', async ({ page, sandbox }) => {
  const { state } = fullApp(sandbox, false)
  const failed = Promise.withResolvers()
  sandbox.apiResponses['GET /api/v1/library'] = () => failed.promise
  await page.goto('/login')
  await page.getByLabel('Email', { exact: true }).fill('reader@example.test')
  await page.getByLabel('Password', { exact: true }).fill('synthetic-password-only')
  await page.getByRole('button', { name: 'Login', exact: true }).click()
  await expect(page).toHaveURL(/\/library$/)
  await expect(page.getByText('Loading your Library…')).toBeVisible()
  failed.resolve({ status: 503, json: { error: { code: 'unavailable', message: 'Synthetic Library failure.' } } })
  await expect(page.locator('.library-empty[role="alert"]')).toContainText('Your Library could not be loaded.')
  expect(sandbox.apiCalls.filter(call => call === 'GET /api/v1/library')).toHaveLength(1)
  sandbox.apiResponses['GET /api/v1/library'] = () => ({ json: { data: state.library } })
  await page.getByRole('button', { name: 'Try again', exact: true }).click()
  await expect(page.locator('.library-grid > article')).toHaveCount(12)
})

test('an open list keeps Undo and recovers after a committed Library removal', async ({ page, sandbox }) => {
  const { state } = fullApp(sandbox)
  state.members['2'].unshift('101')
  await page.clock.install()
  await page.goto('/lists/1')
  const cards = page.locator('.list-collection-grid > article')
  await expect(cards).toHaveCount(4)
  const unaffected = await cards.getByRole('heading').allTextContents()
  const description = state.lists[0].description

  async function scheduleRemoval() {
    await cards.locator('a[href="/media/book/google-books/complete-book-1"]').last().click()
    await page.getByRole('button', { name: 'Remove The Lantern Atlas from Library' }).click()
    await page.locator('.media-detail-back').click()
    await expect(page).toHaveURL(/\/lists\/1$/)
  }

  await scheduleRemoval()
  await page.getByRole('button', { name: 'Undo removal of The Lantern Atlas' }).click()
  await expect(cards).toHaveCount(4)
  expect(state.members['1']).toContain('101')
  expect(state.members['2']).toContain('101')

  await scheduleRemoval()
  const getList = sandbox.apiResponses['GET /api/v1/lists/1']
  sandbox.apiResponses['GET /api/v1/lists/1'] = {
    status: 503, json: { error: { code: 'unavailable', message: 'List refresh failed.' } },
  }
  await page.clock.fastForward(8000)
  await expect(page.getByText('List refresh failed.', { exact: true })).toBeVisible()
  expect(state.members['1']).not.toContain('101')
  expect(state.members['2']).not.toContain('101')
  sandbox.apiResponses['GET /api/v1/lists/1'] = getList
  await page.getByRole('button', { name: 'Try again', exact: true }).click()
  await expect(page.getByRole('heading', { name: 'For a rainy Sunday' })).toBeVisible()
  await expect(page.getByText(description)).toBeVisible()
  await expect(cards).toHaveCount(3)
  expect(await cards.getByRole('heading').allTextContents()).toEqual(unaffected.slice(1))
  expect(sandbox.apiCalls.filter(call => call === 'DELETE /api/v1/library/101')).toHaveLength(1)
})

async function seedImport(page) {
  const saved = JSON.stringify({ version: 2, items: ['legacy-a', 'legacy-b'].map(sourceId => ({
    media: { source: 'google-books', mediaType: 'book', sourceId, title: sourceId },
    userMedia: { mediaKey: 'google-books:book:' + sourceId, status: 'reading', rating: null,
      addedAt: '2021-01-01T00:00:00Z' },
  })) })
  await page.addInitScript(raw => localStorage.setItem('myfunlist_library', raw), saved)
  return saved
}

test('a throttled partial import waits and resumes only pending items', async ({ page, sandbox }) => {
  const { state } = fullApp(sandbox)
  const saved = await seedImport(page)
  const sent = []
  sandbox.apiResponses['POST /api/v1/library/import'] = request => {
    expect(request.headers()['x-account-id']).toBe(state.user.id)
    sent.push(request.postDataJSON().items.map(item => item.media.sourceId))
    return { json: { data: sent.length === 1 ? {
      summary: { imported: 1, existing: 0, duplicate: 0, failed: 1 },
      results: [{ status: 'imported' }, { status: 'failed' }],
      continuation: { indices: [1], reason: 'provider_capacity', retryAfter: 5 },
    } : { summary: { imported: 1, existing: 0, duplicate: 0, failed: 0 } } } }
  }
  await page.clock.install()
  await page.goto('/library')
  const offer = page.getByRole('region', { name: 'Import saved browser items' })
  await offer.getByRole('button', { name: 'Import', exact: true }).click()
  await expect(offer.getByText(/Retrying automatically at/)).toContainText('The provider is busy.')
  await expect(offer.getByText(/1 still pending/)).toBeVisible()
  expect(sent).toEqual([['legacy-a', 'legacy-b']])
  await page.clock.fastForward(4500)
  expect(sent).toHaveLength(1)
  await page.clock.fastForward(1100)
  await expect(offer.getByText(/2 imported/)).toBeVisible()
  expect(sent).toEqual([['legacy-a', 'legacy-b'], ['legacy-b']])
  expect(await page.evaluate(() => localStorage.getItem('myfunlist_library'))).toBe(saved)
})

test('an in-flight partial import cannot continue under another account', async ({ page, sandbox, isMobile }) => {
  const { state } = fullApp(sandbox)
  const saved = await seedImport(page)
  const previous = state.user.id
  const started = Promise.withResolvers()
  const delayed = Promise.withResolvers()
  const sent = []
  sandbox.apiResponses['POST /api/v1/library/import'] = request => {
    sent.push(request.headers()['x-account-id'])
    sandbox.expectAbort(request)
    started.resolve()
    return delayed.promise
  }
  sandbox.apiResponses['POST /api/v1/auth/login'] = () => {
    state.user = { ...state.user, id: '84', email: 'second@example.test' }
    state.authenticated = true
    return { json: { data: { user: state.user } } }
  }
  await page.goto('/profile')
  const offer = page.getByRole('region', { name: 'Import saved browser items' })
  await offer.getByRole('button', { name: 'Import', exact: true }).click()
  await started.promise
  await page.locator('.profile-logout').click()
  await expect(page).toHaveURL(/\/$/)
  delayed.resolve({ json: { data: {
    summary: { imported: 1, existing: 0, duplicate: 0, failed: 1 },
    results: [{ status: 'imported' }, { status: 'failed' }],
    continuation: { indices: [1], reason: null, retryAfter: null },
  } } })
  const header = page.getByRole('banner')
  if (isMobile) await header.getByLabel('Account menu', { exact: true }).click()
  await header.getByRole('link', { name: 'Login', exact: true }).click()
  await page.getByLabel('Email', { exact: true }).fill('second@example.test')
  await page.getByLabel('Password', { exact: true }).fill('synthetic-password-only')
  await page.getByRole('button', { name: 'Login', exact: true }).click()
  await expect(offer.getByRole('button', { name: 'Import', exact: true })).toBeVisible()
  expect(sent).toEqual([previous])
  expect(await page.evaluate(() => localStorage.getItem('myfunlist_library'))).toBe(saved)
})

test('pausing a waiting import stops automatic retries and keeps the browser copy', async ({ page, sandbox }) => {
  fullApp(sandbox)
  const saved = await seedImport(page)
  let calls = 0
  sandbox.apiResponses['POST /api/v1/library/import'] = () => ++calls === 1 ? {
    status: 429, headers: { 'Retry-After': '5' },
    json: { error: { code: 'rate_limited', message: 'Synthetic account limit.' } },
  } : { json: { data: { summary: { imported: 2, existing: 0, duplicate: 0, failed: 0 } } } }
  await page.clock.install()
  await page.goto('/library')
  const offer = page.getByRole('region', { name: 'Import saved browser items' })
  await offer.getByRole('button', { name: 'Import', exact: true }).click()
  await expect(offer.getByText(/Retrying automatically at/)).toBeVisible()
  await offer.getByRole('button', { name: 'Pause import' }).click()
  const resume = offer.getByRole('button', { name: 'Resume import' })
  await expect(resume).toBeVisible()
  await page.clock.fastForward(6000)
  expect(calls).toBe(1)
  await resume.click()
  await expect(offer.getByText(/2 imported/)).toBeVisible()
  expect(calls).toBe(2)
  expect(await page.evaluate(() => localStorage.getItem('myfunlist_library'))).toBe(saved)
})
