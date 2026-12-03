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
