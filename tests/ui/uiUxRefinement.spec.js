import { capture, checkLayout, expect, test } from './fixtures.js'
import { fullApp } from './fullAppFixture.js'

const enabled = process.env.MYFUNLIST_UI_TEST_TIER_LISTS === 'true'
const main = page => page.getByRole('main')
const button = (page, name) => main(page).getByRole('button', { name, exact: true })
const link = (page, name) => main(page).getByRole('link', { name, exact: true })
const theme = page => page.locator('html').getAttribute('data-theme')
const switchTheme = (page, mode) => page.getByRole('button', { name: `Switch to ${mode} mode`, exact: true }).click()

test('guest actions have distinct emphasis, touch targets and keyboard focus', async ({ page }, info) => {
  for (const path of ['/library', '/lists', ...(enabled ? ['/tier-lists'] : [])]) {
    await page.goto(path)
    for (const mode of ['light', 'dark']) {
      if (await theme(page) !== mode) await switchTheme(page, mode)
      const actions = page.locator('.guest-auth-actions')
      const login = actions.getByRole('link', { name: 'Login' })
      const register = actions.getByRole('link', { name: 'Register' })
      await expect(login).toBeVisible()
      const a = await login.boundingBox()
      const b = await register.boundingBox()
      expect(a.height).toBeGreaterThanOrEqual(44)
      expect(a.width).toBeGreaterThanOrEqual(44)
      expect(b.height).toBeGreaterThanOrEqual(44)
      expect(b.width).toBeGreaterThanOrEqual(44)
      expect(b.x - a.x - a.width).toBeGreaterThanOrEqual(8)
      expect(await login.evaluate(el => getComputedStyle(el).backgroundColor)).not.toBe(
        await register.evaluate(el => getComputedStyle(el).backgroundColor))
      expect(new URL(await login.getAttribute('href'), page.url()).searchParams.get('returnTo')).toBe(path)
      await login.focus()
      await page.keyboard.press('Tab')
      await expect(register).toBeFocused()
      expect(await register.evaluate(el => getComputedStyle(el).outlineStyle)).toBe('solid')
      await actions.evaluate(el => { el.style.width = '125px' })
      expect((await register.boundingBox()).y).toBeGreaterThanOrEqual(a.y + a.height)
      await actions.evaluate(el => { el.style.removeProperty('width') })
      if (path === '/lists' && mode === 'dark' && info.project.name === 'mobile') {
        await capture(page, info, 'after-guest-actions', page.locator('.library-empty'))
      }
    }
  }
})

async function placeholder(locator) {
  return locator.evaluate(el => {
    const text = getComputedStyle(el, '::placeholder')
    return { foreground: text.color, background: getComputedStyle(el).backgroundColor, opacity: Number(text.opacity) }
  })
}

function luminance(rgb) {
  const channels = rgb.match(/\d+/g).map(value => Number(value) / 255)
    .map(value => value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4)
  return 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2]
}

test('computed search placeholder contrast meets 4.5:1 in both themes', async ({ page, sandbox }, info) => {
  fullApp(sandbox)
  sandbox.openLibraryHarness = true
  sandbox.apiResponses['GET /api/v1/community'] = { json: { data: { items: [], nextPage: null, tierListsEnabled: enabled } } }
  const inputs = [
    ['/', '#home-query'], ['/discover?type=book&provider=google-books', '#book-query'],
    ['/tests/ui/open-library.html?type=book&provider=open-library', '#open-library-query'],
    ['/library', '#library-title-query'], ['/community', 'input[aria-label="Search Community"]'],
  ]
  for (const [path, selector] of inputs) {
    await page.goto(path)
    const input = page.locator(selector)
    await expect(input).toBeVisible()
    for (const mode of ['light', 'dark']) {
      if (await theme(page) !== mode) await switchTheme(page, mode)
      const { foreground, background, opacity } = await placeholder(input)
      expect(opacity).toBe(1)
      if (path === '/') {
        expect([foreground, background]).toEqual(mode === 'light'
          ? ['rgb(97, 107, 92)', 'rgb(255, 255, 255)']
          : ['rgb(172, 182, 167)', 'rgb(25, 30, 25)'])
      }
      const colors = [luminance(foreground), luminance(background)].sort((a, b) => b - a)
      const ratio = (colors[0] + 0.05) / (colors[1] + 0.05)
      expect(ratio, `${selector} ${mode} ${foreground} on ${background}`).toBeGreaterThanOrEqual(4.5)
      if (path === '/' && mode === 'dark' && info.project.name === 'mobile') {
        await capture(page, info, 'after-dark-placeholder', page.locator('.home-search'))
      }
    }
  }
})

test('Books filter text fits at 320, 360, 390 and desktop widths', async ({ page, sandbox }, info) => {
  sandbox.openLibraryHarness = true
  for (const provider of ['google-books', 'open-library']) {
    const open = provider === 'open-library'
    const entry = open ? '/tests/ui/open-library.html' : '/discover'
    await page.goto(`${entry}?type=book&provider=${provider}`)
    for (const width of [320, 360, 390, 1440]) {
      await page.setViewportSize({ width, height: width < 400 ? 640 : 900 })
      const select = page.locator(open ? '#open-library-language' : '#book-search-language')
      await expect(select).toHaveValue('any')
      const fit = await select.evaluate(el => {
        const style = getComputedStyle(el)
        const context = document.createElement('canvas').getContext('2d')
        context.font = `${style.fontWeight} ${style.fontSize} ${style.fontFamily}`
        const title = el.selectedOptions[0].text
        const width = el.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight) - 16
        return { title, selectedWidth: context.measureText(title).width, width }
      })
      expect(fit.title).toBe('Any language')
      expect(fit.width, `${provider} at ${width}px`).toBeGreaterThanOrEqual(fit.selectedWidth)
      await select.selectOption('nl')
      await expect(select).toHaveValue('nl')
      await select.selectOption('any')
      await expect(select).toHaveValue('any')
      await checkLayout(page)
      if (width === 320 && !open && info.project.name === 'mobile') {
        await capture(page, info, 'after-books-320', page.locator('.book-search-panel'), true)
      }
    }
  }
})

test('Custom List delete requires confirmation, restores focus and prevents duplicate writes', async ({ page, sandbox }, info) => {
  const { state } = fullApp(sandbox)
  const key = 'DELETE /api/v1/lists/1'
  const remove = sandbox.apiResponses[key]
  const pending = Promise.withResolvers()
  sandbox.apiResponses[key] = () => ({ status: 503, json: { error: { code: 'unavailable', message: 'Synthetic list deletion failed.' } } })
  await page.goto('/lists/1')
  const opener = button(page, 'Delete list')
  await opener.click()
  const dialog = page.getByRole('dialog', { name: 'Delete this list?' })
  await expect(dialog).toContainText('“For a rainy Sunday” and its list memberships will be permanently deleted.')
  await expect(dialog.getByRole('button', { name: 'Close dialog' })).toBeFocused()
  if (info.project.name === 'mobile') await capture(page, info, 'after-list-confirmation', dialog)
  await page.keyboard.press('Tab')
  await expect(dialog.getByRole('button', { name: 'Cancel' })).toBeFocused()
  await page.keyboard.press('Escape')
  await expect(dialog).toHaveCount(0)
  await expect(opener).toBeFocused()
  expect(sandbox.apiCalls.filter(call => call === key)).toHaveLength(0)
  await opener.click()
  const confirm = dialog.getByRole('button', { name: 'Delete list' })
  await confirm.click()
  await expect(page.locator('.list-error[role="alert"]')).toHaveText('Synthetic list deletion failed.')
  await expect(opener).toBeFocused()
  sandbox.apiResponses[key] = () => pending.promise
  await opener.click()
  await confirm.click()
  await expect(dialog.getByRole('button', { name: 'Deleting…' })).toBeDisabled()
  await expect.poll(() => sandbox.apiCalls.filter(call => call === key)).toHaveLength(2)
  for (let press = 1; press <= 5; press++) {
    await page.keyboard.press('Escape')
    await expect(dialog.and(page.locator(':modal')), `Escape press ${press}`).toBeVisible()
  }
  await page.keyboard.press('Enter')
  expect(sandbox.apiCalls.filter(call => call === key)).toHaveLength(2)
  pending.resolve(remove())
  await expect(page).toHaveURL('/lists')
  expect(state.library).toHaveLength(12)
  expect(sandbox.apiCalls.filter(call => call === key)).toHaveLength(2)
})

for (const reloadFails of [false, true]) {
  test(`Custom List delete waits for a verified target when the reload ${reloadFails ? 'fails' : 'succeeds'}`, async ({ page, sandbox }) => {
    const { state } = fullApp(sandbox)
    await page.clock.install()
    await page.goto('/lists/1')
    await page.locator('.list-collection-grid a[href="/media/book/google-books/complete-book-1"]').last().click()
    await button(page, 'Remove The Lantern Atlas from Library').click()
    await link(page, '← Back to List').click()
    const opener = button(page, 'Delete list')
    await opener.click()

    const key = 'GET /api/v1/lists/1'
    const getList = sandbox.apiResponses[key]
    const pending = Promise.withResolvers()
    sandbox.apiResponses[key] = () => pending.promise
    const dialog = page.getByRole('dialog', { name: 'Delete this list?' })
    const confirm = dialog.getByRole('button', { name: 'Delete list', exact: true })
    const deletes = () => sandbox.apiCalls.filter(call => call === 'DELETE /api/v1/lists/1')
    try {
      await page.clock.fastForward(8000)
      await expect(dialog.getByRole('status')).toHaveText('Refreshing this list before deletion…')
      await expect(confirm).toBeDisabled()
      await dialog.getByRole('button', { name: 'Cancel' }).focus()
      await page.keyboard.press('Tab')
      await expect(confirm).not.toBeFocused()
      expect(deletes()).toHaveLength(0)
    } finally {
      pending.resolve(reloadFails
        ? { status: 503, json: { error: { code: 'unavailable', message: 'List refresh failed.' } } }
        : getList())
    }

    if (reloadFails) {
      await expect(dialog.getByRole('status')).toContainText('This list could not be verified.')
      await expect(confirm).toBeDisabled()
      expect(deletes()).toHaveLength(0)
      await page.keyboard.press('Escape')
      await expect(dialog).toHaveCount(0)
      await expect(link(page, '← All lists')).toBeFocused()
      await expect(page.getByText('List refresh failed.', { exact: true })).toBeVisible()
      sandbox.apiResponses[key] = getList
      await button(page, 'Try again').click()
      await opener.click()
    }

    await expect(confirm).toBeEnabled()
    await confirm.click()
    await expect(page).toHaveURL('/lists')
    expect(deletes()).toHaveLength(1)
    expect(state.lists.map(list => list.id)).toEqual(['2'])
  })
}

test('Library Clear filters keeps sort, density and account-owned items', async ({ page, sandbox }) => {
  const { state } = fullApp(sandbox)
  await page.goto('/library')
  await button(page, 'Compact').click()
  await page.getByLabel('Sort by').selectOption('title')
  await button(page, 'Books').click()
  await page.getByLabel('Filter by status').selectOption('reading')
  await page.getByLabel('Search your Library').fill('Missing fictional title')
  await expect(page.getByText('No items match the selected filters.')).toBeVisible()
  await button(page, 'Clear filters').click()
  await expect(page.getByLabel('Search your Library')).toHaveValue('')
  await expect(page.getByLabel('Search your Library')).toBeFocused()
  await expect(page.getByLabel('Filter by status')).toHaveCount(0)
  await expect(button(page, 'All')).toHaveAttribute('aria-pressed', 'true')
  await expect(button(page, 'Compact')).toHaveAttribute('aria-pressed', 'true')
  await expect(page.getByLabel('Sort by')).toHaveValue('title')
  await expect(page.locator('.library-grid > article')).toHaveCount(12)
  expect(state.library).toHaveLength(12)
})

test('Community empty actions respect session and Tier Lists availability', async ({ page, sandbox }) => {
  const { state } = fullApp(sandbox, false)
  const response = value => ({ json: { data: { items: [], nextPage: null, tierListsEnabled: value } } })
  sandbox.apiResponses['GET /api/v1/community'] = () => response(enabled)
  await page.goto('/community')
  await expect(link(page, 'Log in to create a list')).toBeVisible()
  await page.getByRole('tab', { name: 'People' }).click()
  await expect(link(page, 'Explore Discover')).toHaveAttribute('href', '/discover')
  const tier = page.getByRole('tab', { name: 'Tier Lists', exact: true })
  if (enabled) {
    await tier.click()
    const create = link(page, 'Log in to create a tier list')
    await expect(create).toBeVisible()
    expect(new URL(await create.getAttribute('href'), page.url()).searchParams.get('returnTo')).toBe('/tier-lists/new')
    sandbox.apiResponses['GET /api/v1/community'] = () => response(false)
    await page.reload()
    await expect(tier).toHaveCount(0)
    await expect(link(page, 'Log in to create a list')).toBeVisible()
    sandbox.apiResponses['GET /api/v1/community'] = () => response(true)
  } else {
    await expect(tier).toHaveCount(0)
  }
  await page.getByRole('tab', { name: 'Custom Lists' }).click()
  await link(page, 'Log in to create a list').click()
  await page.getByLabel('Email', { exact: true }).fill('reader@example.test')
  await page.getByLabel('Password', { exact: true }).fill('synthetic-password-only')
  await button(page, 'Login').click()
  await expect(page).toHaveURL('/lists?create=1')
  await expect(page.getByLabel('Title', { exact: true })).toBeEnabled()
  await page.goto('/community')
  await expect(link(page, 'Create a list')).toHaveAttribute('href', '/lists?create=1')
  if (enabled) {
    await tier.click()
    await link(page, 'Create a tier list').click()
    await expect(page).toHaveURL('/tier-lists/new')
    await expect(page.getByLabel('Title', { exact: true })).toBeVisible()
  }
  expect(state.lists).toHaveLength(2)
  expect(sandbox.apiCalls.some(call => call.startsWith('POST /api/v1/lists'))).toBe(false)
})
