import { test, expect, capture, checkLayout } from './fixtures.js'
import { fullApp } from './fullAppFixture.js'

const ok = data => ({ json: { data } })
const unavailable = { status: 404, json: { error: { code: 'list_not_found', message: 'List not found.' } } }
const tierListsEnabled = process.env.MYFUNLIST_UI_TEST_TIER_LISTS === 'true'

for (const kind of ['lists', 'tier-lists']) {
  test(kind + ' can share viewing only and revoke old links', async ({ page, context, sandbox }, info) => {
    test.skip(kind === 'tier-lists' && !tierListsEnabled, 'The Tier Lists editor uses the isolated opt-in flag.')
    const { state, records } = fullApp(sandbox)
    const ownerPath = '/' + kind + '/1'
    const settingsPath = '/api/v1/list-sharing/' + kind + '/1'
    const provider = records.book[0]
    const card = { source: provider.source, mediaType: provider.mediaType, title: provider.title, artworkImage: provider.coverImage }
    const novel = { source: 'custom', mediaType: 'book', sourceId: '57e31a84-5088-4fb4-b87d-20d811ddc45d',
      title: 'The Glass Orchard', year: 2024, artworkImage: null }
    const tier = { key: 'top', name: 'Favorites', color: 'Teal', items: [{ ...card, sourceId: provider.sourceId }, novel] }
    const date = '2026-11-30T11:00:00Z'
    sandbox.apiResponses['GET /api/v1/tier-lists/1'] = ok({
      id: '1', title: 'Personal rankings', description: 'A synthetic private board.', revision: 1,
      allowedTypes: ['book'], createdAt: date, updatedAt: date, tiers: [tier], unranked: [],
    })
    let sharing = { visibility: 'private', shareToken: null }
    let version = 0
    sandbox.apiResponses['GET ' + settingsPath] = () => ok(sharing)
    sandbox.apiResponses['PUT ' + settingsPath] = request => {
      expect(request.headers()['x-csrf-token']).toBe('synthetic-complete-token')
      const { visibility } = request.postDataJSON()
      sharing = { visibility, shareToken: visibility === 'private' ? null : (++version).toString(16).repeat(64) }
      return ok(sharing)
    }
    sandbox.apiResponses['GET /api/v1/shared/' + kind] = request => {
      expect(new URL(request.url()).search).toBe('')
      expect(request.headers().cookie).toBeUndefined()
      if (!sharing.shareToken || request.headers()['x-list-share-token'] !== sharing.shareToken) return unavailable
      const fields = { visibility: sharing.visibility, title: kind === 'lists' ? state.lists[0].title : 'Personal rankings',
        description: 'A read-only synthetic collection.' }
      const { sourceId, ...sharedNovel } = novel
      return ok(kind === 'lists' ? { ...fields, items: [card] } : {
        ...fields, tiers: [{ name: tier.name, color: tier.color, items: [card, sharedNovel] }], unranked: [],
      })
    }
    await context.addCookies([{ name: 'synthetic-owner-check', value: 'synthetic', url: 'http://127.0.0.1:4179' }])
    await page.addInitScript(() => {
      Object.defineProperty(navigator, 'clipboard', { value: { writeText: async value => { window.copiedShareLink = value } } })
    })
    const openSettings = async () => {
      if (kind === 'tier-lists') await page.getByRole('button', { name: 'Edit details' }).click()
      await page.getByText('Sharing settings', { exact: true }).click()
    }
    const setVisibility = async value => {
      await page.getByLabel('Visibility').selectOption(value)
      await page.getByRole('button', { name: 'Save visibility' }).click()
      await expect(page.getByText('Sharing settings saved.')).toBeVisible()
    }

    await page.goto(ownerPath)
    await openSettings()
    await expect(page.getByLabel('Visibility')).toHaveValue('private')
    await expect(page.getByRole('button', { name: 'Copy Link' })).toHaveCount(0)
    await setVisibility('unlisted')
    await page.getByRole('button', { name: 'Copy Link' }).click()
    await expect(page.getByText('Link copied.')).toBeVisible()
    const unlistedLink = await page.evaluate(() => window.copiedShareLink)
    expect(new URL(unlistedLink).hash).toBe('#' + sharing.shareToken)

    state.authenticated = false
    await page.goto(unlistedLink)
    const shared = page.locator('.shared-list')
    await expect(shared.getByRole('heading', { name: kind === 'lists' ? state.lists[0].title : 'Personal rankings' })).toBeVisible()
    await expect(shared.getByRole('article', { name: card.title })).toBeVisible()
    await expect(shared.getByRole('button')).toHaveCount(0)
    if (kind === 'tier-lists') {
      const rank = shared.getByRole('region', { name: 'Favorites' })
      await expect(rank).toHaveAttribute('data-color', 'Teal')
      await expect(rank.getByRole('heading', { level: 3 })).toHaveText([card.title, novel.title])
      await expect(rank).toContainText('Custom · 2024')
      await expect(rank).toContainText('No cover')
      await expect(shared.getByRole('heading', { name: 'Unranked' })).toBeVisible()
    }
    if (info.project.name === 'mobile') {
      await page.getByRole('button', { name: 'Switch to dark mode' }).filter({ visible: true }).click()
      await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark')
    }
    const skip = page.getByRole('link', { name: 'Skip to content' })
    await skip.focus()
    await page.keyboard.press('Enter')
    await expect(page).toHaveURL(unlistedLink)
    await expect(page.getByRole('main')).toBeFocused()
    await page.getByRole('main').blur()
    await checkLayout(page)
    await capture(page, info, 'shared-' + kind, shared, true)

    state.authenticated = true
    await page.goto(ownerPath)
    await openSettings()
    await setVisibility('public')
    const publicLink = await page.getByLabel('Share link').inputValue()
    expect(publicLink).not.toBe(unlistedLink)
    state.authenticated = false
    await page.goto(unlistedLink)
    await expect(shared.getByRole('heading', { name: 'Shared list unavailable' })).toBeVisible()
    await page.goto(publicLink)
    await expect(shared.getByText(kind === 'lists' ? 'Public Custom List' : 'Public Tier List')).toBeVisible()

    state.authenticated = true
    await page.goto(ownerPath)
    await openSettings()
    await expect(page.getByLabel('Visibility')).toHaveValue('public')
    await page.getByRole('button', { name: 'Replace link' }).click()
    await expect(page.getByText('Link replaced. The previous link no longer works.')).toBeVisible()
    const replacement = await page.getByLabel('Share link').inputValue()
    expect(replacement).not.toBe(publicLink)
    await setVisibility('private')
    await expect(page.getByRole('button', { name: 'Copy Link' })).toHaveCount(0)
    state.authenticated = false
    await page.goto(replacement)
    await expect(shared.getByRole('heading', { name: 'Shared list unavailable' })).toBeVisible()
  })
}
