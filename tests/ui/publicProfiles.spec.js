import { test, expect, checkLayout, capture } from './fixtures.js'
import { fullApp } from './fullAppFixture.js'

const ok = data => ({ json: { data } })
const missing = { status: 404, json: { error: { code: 'profile_not_found', message: 'Profile not found.' } } }
const tierEnabled = process.env.MYFUNLIST_UI_TEST_TIER_LISTS === 'true'
const avatarUrl = 'https://ui-fixtures.invalid/cover.svg'
const brokenImage = 'https://ui-fixtures.invalid/broken-avatar.jpg'
const initialProfile = { username: 'alex_reader', displayName: 'Alex Reader', biography: 'Stories for slow evenings.\nRecent favourites are below.', avatarUrl }
const token = 'a'.repeat(64)
const previewCard = {
  title: 'Stories for a rainy Sunday', description: 'Quiet worlds and strange places.', itemCount: 4, shareToken: token,
  artwork: [{ title: 'The Lantern Atlas', artworkImage: avatarUrl, source: 'google-books', mediaType: 'book' }],
  tierColors: [],
}

function payload(profile, items = [previewCard], overrides = {}) {
  return { profile, counts: { lists: items.length, 'tier-lists': 0 }, items, tierListsEnabled: true, nextCursor: null, ...overrides }
}

async function toggleTheme(page) {
  await page.getByRole('button', { name: 'Switch to dark mode' }).filter({ visible: true }).click()
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark')
  await checkLayout(page)
}

test('Owner edits, checks availability, previews a private draft and copies the saved Public link', async ({ page, sandbox }, info) => {
  const { state } = fullApp(sandbox)
  const saveProfile = sandbox.apiResponses['PATCH /api/v1/profile']
  let conflict = true
  sandbox.apiResponses['GET /api/v1/profile/username-availability'] = request => {
    expect(new URL(request.url()).searchParams.get('username')).toBe('Alex_Reader')
    return ok({ available: true, username: 'alex_reader' })
  }
  sandbox.apiResponses['GET /api/v1/profile/preview'] = () => ok(payload({ ...initialProfile, username: null }))
  sandbox.apiResponses['PATCH /api/v1/profile'] = request => {
    expect(request.headers()['x-csrf-token']).toBe('synthetic-complete-token')
    if (conflict) {
      conflict = false
      return { status: 409, json: { error: { code: 'username_in_use', message: 'Unavailable',
        fields: { username: 'This username is already in use.' } } } }
    }
    return saveProfile(request)
  }
  await page.addInitScript(() => {
    Object.defineProperty(navigator, 'clipboard', { value: { writeText: async value => { window.copiedProfileLink = value } } })
  })
  await page.goto('/profile')
  const editor = page.getByRole('region', { name: 'Public Profile' })
  const copy = editor.getByRole('button', { name: 'Copy Profile Link' })
  const preview = editor.getByRole('button', { name: 'Preview Profile' })
  const username = editor.getByLabel('Username', { exact: true })
  await expect(editor.getByLabel('Profile visibility')).toHaveValue('private')
  await expect(copy).toBeDisabled()
  await editor.getByLabel('Avatar URL').fill('https://localhost/avatar')
  await expect(editor.locator('.public-profile-avatar')).toHaveText('AR')
  await editor.getByLabel('Avatar URL').fill(avatarUrl)
  await expect(editor.locator('.public-profile-avatar img')).toHaveAttribute('referrerpolicy', 'no-referrer')
  await username.fill('Alex_Reader')
  await editor.getByLabel('Biography', { exact: true }).fill('First line 📚\n<strong>Plain text</strong>')
  await expect(editor.getByText('40 / 500 characters')).toBeVisible()
  await editor.getByRole('button', { name: 'Check availability' }).click()
  await expect(editor.getByText('@alex_reader is available.')).toBeVisible()
  await expect(editor.getByLabel('Profile URL')).toHaveValue('http://127.0.0.1:4179/u/alex_reader')
  await checkLayout(page)
  await capture(page, info, 'profile-settings-light', username)

  await preview.click()
  await expect(page.getByText('Private preview', { exact: false })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Alex Reader', exact: true })).toBeVisible()
  await expect(page.getByRole('link', { name: /Stories for a rainy Sunday/ })).toBeVisible()
  await expect(page.locator('.public-profile-bio')).toContainText('<strong>Plain text</strong>')
  await expect(page.locator('.public-profile-bio strong')).toHaveCount(0)
  expect(sandbox.apiCalls).not.toContain('PATCH /api/v1/profile')
  expect(state.publicProfile.visibility).toBe('private')
  await page.getByRole('button', { name: 'Back to profile settings' }).click()
  await expect(preview).toBeFocused()
  await expect(username).toHaveValue('Alex_Reader')

  await editor.getByLabel('Profile visibility').selectOption('public')
  await expect(copy).toBeDisabled()
  await editor.getByRole('button', { name: 'Save profile changes' }).click()
  await expect(editor.getByRole('alert')).toHaveText('This username is already in use.')
  await expect(username).toBeFocused()
  await expect(editor.getByLabel('Biography', { exact: true })).toHaveValue('First line 📚\n<strong>Plain text</strong>')
  await editor.getByRole('button', { name: 'Save profile changes' }).click()
  await expect(editor.getByText('Profile saved.')).toBeVisible()
  await expect(username).toHaveValue('alex_reader')
  await copy.click()
  await expect(editor.getByText('Profile link copied.')).toBeVisible()
  expect(await page.evaluate(() => window.copiedProfileLink)).toBe('http://127.0.0.1:4179/u/alex_reader')
  await expect(page.getByRole('region', { name: 'Account Settings' })).toContainText('reader@example.test')
  await toggleTheme(page)
  await capture(page, info, 'profile-settings-dark', username)
})

test('Guest opens and refreshes a profile, retries, browses pages and follows a sharing link', async ({ page, context, sandbox }, info) => {
  fullApp(sandbox, false)
  sandbox.artwork[brokenImage] = { contentType: 'image/jpeg', body: 'broken synthetic image' }
  let serverError = true
  let hidden = false
  let noLists = false
  let emptyKind = ''
  await context.addCookies([{ name: 'synthetic-profile-cookie', value: 'ignored', url: 'http://127.0.0.1:4179' }])
  sandbox.apiResponses['GET /api/v1/public-profiles/alex_reader'] = request => {
    expect(request.headers().cookie).toBeUndefined()
    if (serverError) {
      serverError = false
      return { status: 503, json: { error: { code: 'service_unavailable', message: 'Unavailable' } } }
    }
    if (hidden) return missing
    const query = new URL(request.url()).searchParams
    const profile = { ...initialProfile, avatarUrl: brokenImage }
    if (noLists) return ok(payload(profile, []))
    const counts = { lists: 2, 'tier-lists': 1 }
    if (emptyKind) counts[emptyKind] = 0
    if (query.get('kind') === emptyKind) return ok(payload(profile, [], { counts }))
    if (query.get('kind') === 'tier-lists') {
      return ok(payload(profile, [{ ...previewCard, title: 'Top reads', tierColors: ['Lime', 'Amber', 'Teal'] }], { counts }))
    }
    if (query.get('after') === '42') {
      return ok(payload(profile, [{ ...previewCard, title: 'The second collection', artwork: [] }], { counts }))
    }
    return ok(payload(profile, [previewCard], { counts, nextCursor: '42' }))
  }
  const shared = { title: previewCard.title, description: previewCard.description, visibility: 'public', items: previewCard.artwork }
  sandbox.apiResponses['GET /api/v1/shared/lists'] = request => {
    expect(request.headers()['x-list-share-token']).toBe(token)
    return ok(shared)
  }
  await page.goto('/u/alex_reader')
  await expect(page.getByRole('heading', { name: 'Profile unavailable' })).toBeVisible()
  await page.getByRole('button', { name: 'Retry', exact: true }).click()
  await expect(page.getByRole('heading', { name: 'Alex Reader', exact: true })).toBeVisible()
  await expect(page.locator('.public-profile-avatar')).toHaveText('AR')
  await expect(page.getByText('2 Public Custom Lists')).toBeVisible()
  await expect(page.getByText('reader@example.test')).toHaveCount(0)
  await checkLayout(page)
  await capture(page, info, 'public-profile-light', page.getByRole('heading', { name: 'Alex Reader', exact: true }))

  await page.getByRole('button', { name: 'Next', exact: true }).click()
  await expect(page.getByRole('link', { name: /The second collection/ })).toBeVisible()
  await expect(page.getByText('No artwork')).toBeVisible()
  await page.getByRole('button', { name: 'Previous', exact: true }).click()
  await expect(page.getByRole('link', { name: /Stories for a rainy Sunday/ })).toBeVisible()
  if (tierEnabled) {
    const customTab = page.getByRole('tab', { name: 'Custom Lists' })
    const tierTab = page.getByRole('tab', { name: 'Tier Lists' })
    await customTab.focus()
    await customTab.press('ArrowRight')
    await expect(tierTab).toBeFocused()
    await tierTab.press('Enter')
    await expect(tierTab).toHaveAttribute('aria-selected', 'true')
    await expect(page.getByText('1 Public Tier List', { exact: true })).toBeVisible()
    await expect(page.getByRole('link', { name: /Top reads/ })).toBeVisible()
    await expect(page.locator('.public-list-tiers span')).toHaveCount(3)
    await toggleTheme(page)
    await capture(page, info, 'public-profile-dark', page.getByRole('heading', { name: 'Alex Reader', exact: true }))
    await customTab.click()
  } else {
    await expect(page.getByRole('tab', { name: 'Tier Lists' })).toHaveCount(0)
    await expect(page.getByText('1 Public Tier List', { exact: true })).toHaveCount(0)
  }
  await page.getByRole('link', { name: /Stories for a rainy Sunday/ }).click()
  await expect(page).toHaveURL('/shared/lists#' + token)
  await expect(page.getByRole('heading', { name: previewCard.title, exact: true })).toBeVisible()
  await page.goBack()
  await expect(page.getByRole('heading', { name: 'Alex Reader', exact: true })).toBeVisible()
  if (tierEnabled) {
    emptyKind = 'lists'
    await page.reload()
    await expect(page.getByText('There are no public custom lists yet.')).toBeVisible()
    emptyKind = 'tier-lists'
    await page.getByRole('tab', { name: 'Tier Lists' }).click()
    await expect(page.getByText('There are no public tier lists yet.')).toBeVisible()
  }
  noLists = true
  await page.reload()
  await expect(page.getByText('There are no public lists yet.')).toBeVisible()
  hidden = true
  await page.reload()
  await expect(page.getByRole('heading', { name: 'Profile not found' })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Alex Reader', exact: true })).toHaveCount(0)
})
