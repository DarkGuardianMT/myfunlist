import { test, expect, capture, checkLayout } from './fixtures.js'
import { fullApp } from './fullAppFixture.js'

const enabled = process.env.MYFUNLIST_UI_TEST_TIER_LISTS === 'true'
const tabBar = page => page.getByRole('navigation', { name: 'List types' })
const account = page => page.getByLabel('Account menu', { exact: true })
const header = page => page.getByRole('banner')
const navigation = page => page.getByRole('navigation', { name: /^(Main|Mobile) navigation$/ })

async function expectSelectedTab(page, title) {
  await expect(page.getByRole('heading', { name: 'My Lists', exact: true })).toBeVisible()
  await expect(tabBar(page).getByRole('link')).toHaveText(['Custom Lists', 'Tier Lists'])
  await expect(tabBar(page).locator('[aria-current="page"]')).toHaveText(title)
}

test('guest navigation and account controls fit narrow and wide layouts', async ({ page }, info) => {
  const mobile = info.project.name === 'mobile'
  await page.goto('/lists')
  await expect(page.getByText('Log in or register to view your Custom Lists.')).toBeVisible()
  const labels = ['Discover', 'Library', 'Lists', 'Community']
  await expect(navigation(page).getByRole('link')).toHaveText(mobile ? ['Home', ...labels] : labels)
  await expect(header(page).getByRole('link', { name: 'MyFunList home' })).toHaveAttribute('href', '/')

  for (const width of mobile ? [320, 390, 640] : [641, 768, 1024, 1440]) {
    await page.setViewportSize({ width, height: 900 })
    await checkLayout(page)
    for (const control of await navigation(page).getByRole('link').all()) {
      const box = await control.boundingBox()
      expect(box.height).toBeGreaterThanOrEqual(44)
      expect(box.width).toBeGreaterThanOrEqual(44)
      expect(box.x + box.width).toBeLessThanOrEqual(width)
    }
  }
  if (mobile) {
    await account(page).press('Enter')
    await expect(header(page).getByRole('link', { name: 'Create an account' })).toBeVisible()
    await account(page).press('Escape')
    await expect(account(page)).toBeFocused()
    await account(page).press('Enter')
  } else {
    await expect(header(page).getByRole('link', { name: 'Register' })).toBeVisible()
  }
  await header(page).getByRole('link', { name: 'Login' }).click()
  await expect(page).toHaveURL('/login')
})

test('signed-in Lists hub preserves history, deep links, editors and both themes', async ({ page, sandbox }, info) => {
  test.skip(!enabled, 'Run with the Tier Lists frontend flag enabled.')
  fullApp(sandbox)
  const date = '2026-10-20T12:00:00Z'
  const summary = { id: '42', title: 'After Hours', description: 'Stories from a fictional catalogue.',
    allowedTypes: ['movie', 'book'], revision: 1, createdAt: date, updatedAt: date, itemCount: 0 }
  const board = { ...summary, tiers: [{ key: 's', name: 'S', color: 'Lime', items: [] }], unranked: [] }
  sandbox.apiResponses['GET /api/v1/tier-lists'] = { json: { data: { boards: [summary], nextCursor: null } } }
  sandbox.apiResponses['GET /api/v1/tier-lists/42'] = { json: { data: board } }

  await page.goto('/library')
  await navigation(page).getByRole('link', { name: 'Lists', exact: true }).click()
  await expectSelectedTab(page, 'Custom Lists')
  const heading = page.getByRole('heading', { name: 'My Lists' })
  const headingPosition = element => element.getBoundingClientRect().top + window.scrollY
  const headingTop = await heading.evaluate(headingPosition)
  const customList = page.getByRole('link', { name: 'For a rainy Sunday', exact: true })
  await expect(customList).toBeVisible()
  await page.getByText('Create a list', { exact: true }).click()
  await expect(page.getByRole('button', { name: 'Create list', exact: true })).toBeEnabled()
  await page.getByRole('button', { name: 'Cancel', exact: true }).click()
  await checkLayout(page)
  await capture(page, info, 'custom-lists-light', null, true)

  await header(page).getByRole('button', { name: 'Switch to dark mode' }).press('Enter')
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark')
  await capture(page, info, 'custom-lists-dark', null, true)

  const tierTab = tabBar(page).getByRole('link', { name: 'Tier Lists' })
  await tierTab.focus()
  expect(await tierTab.evaluate(tab => getComputedStyle(tab).outlineStyle)).toBe('solid')
  await tierTab.press('Enter')
  await expect(page).toHaveURL('/tier-lists')
  await expectSelectedTab(page, 'Tier Lists')
  await expect(page.getByRole('link', { name: 'Open After Hours' })).toBeVisible()
  await expect(navigation(page).locator('[aria-current="location"]')).toHaveText('Lists')
  await expect(heading).toBeFocused()
  expect(await heading.evaluate(headingPosition)).toBe(headingTop)
  await heading.blur()
  await checkLayout(page)
  await capture(page, info, 'tier-lists-dark', null, true)
  await header(page).getByRole('button', { name: 'Switch to light mode' }).click()
  await capture(page, info, 'tier-lists-light', null, true)

  await page.goBack()
  await expect(page).toHaveURL('/lists')
  await expectSelectedTab(page, 'Custom Lists')
  await page.goForward()
  await expect(page).toHaveURL('/tier-lists')
  await expectSelectedTab(page, 'Tier Lists')
  await page.getByRole('link', { name: 'Create Tier List', exact: true }).click()
  await expect(page).toHaveURL('/tier-lists/new')
  await expect(page.getByRole('heading', { name: 'Create Tier List' })).toBeVisible()
  await expect(navigation(page).locator('[aria-current="location"]')).toHaveText('Lists')
  await page.reload()
  await expect(page.getByRole('heading', { name: 'Create Tier List' })).toBeVisible()

  await page.goto('/tier-lists/42')
  await expect(page.getByRole('heading', { name: 'After Hours' })).toBeVisible()
  await page.getByRole('button', { name: 'Edit details' }).click()
  await expect(page.getByLabel('Title', { exact: true })).toBeVisible()
  await expect(navigation(page).locator('[aria-current="location"]')).toHaveText('Lists')
  await navigation(page).getByRole('link', { name: 'Lists' }).click()
  await expectSelectedTab(page, 'Custom Lists')
  await customList.click()
  await expect(page).toHaveURL('/lists/1')
  await expect(navigation(page).locator('[aria-current="location"]')).toHaveText('Lists')
  await page.reload()
  await expect(page.getByRole('heading', { name: 'For a rainy Sunday' })).toBeVisible()

  await account(page).click()
  await header(page).getByRole('link', { name: 'Account settings' }).click()
  await expect(page.getByRole('heading', { name: 'Account Settings', exact: true })).toBeVisible()
  await expect(page.locator('.account-menu')).not.toHaveAttribute('open')
})

test('guest list tabs keep each sign-in prompt and hide private creation actions', async ({ page, sandbox }) => {
  test.skip(!enabled, 'Run with the Tier Lists frontend flag enabled.')
  await page.goto('/tier-lists')
  await expectSelectedTab(page, 'Tier Lists')
  await expect(page.getByText('Log in or register to view your Tier Lists.')).toBeVisible()
  await expect(page.getByRole('link', { name: 'Create Tier List' })).toHaveCount(0)
  await tabBar(page).getByRole('link', { name: 'Custom Lists' }).click()
  await expectSelectedTab(page, 'Custom Lists')
  await expect(page.getByText('Log in or register to view your Custom Lists.')).toBeVisible()
  await expect(page.getByText('Create a list', { exact: true })).toHaveCount(0)
  expect(sandbox.apiCalls).toEqual([])
})

test('disabled Tier Lists returns private deep links to Custom Lists', async ({ page, sandbox }) => {
  test.skip(enabled, 'Run with the default disabled flag.')
  fullApp(sandbox)
  for (const url of ['/tier-lists', '/tier-lists/new', '/tier-lists/42']) {
    await page.goto(url)
    await expect(page).toHaveURL('/lists')
    await expect(page.getByRole('heading', { name: 'My Lists' })).toBeVisible()
    await expect(tabBar(page)).toHaveCount(0)
    await expect(page.getByRole('link', { name: 'For a rainy Sunday', exact: true })).toBeVisible()
  }
  expect(sandbox.apiCalls.filter(call => call.includes('/tier-lists'))).toEqual([])
})
