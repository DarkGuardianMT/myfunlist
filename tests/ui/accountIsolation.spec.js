import { test, expect } from './fixtures.js'
import { fullApp } from './fullAppFixture.js'

const ok = data => ({ json: { data } })
const failure = (status, code) => ({ status, json: { error: { code } } })
const accountB = { id: '202', email: 'second@example.test', displayName: 'Second fixture account' }
const button = (page, name) => page.getByRole('button', { name, exact: true })
const accountMenu = page => page.getByLabel('Account menu')
const logoutButton = page => button(page.getByRole('banner'), 'Logout')

function sessionFixture(sandbox) {
  const { state, records } = fullApp(sandbox)
  const accountA = { ...state.user }
  const session = { token: 'fixture-token-1', attempts: [], writes: [], tokenReads: 0 }
  const api = sandbox.apiResponses
  const privateRoute = (key, reply) => {
    api[key] = async request => {
      const { 'x-account-id': account, 'x-csrf-token': token } = await request.allHeaders()
      const bootstrap = key === 'GET /api/v1/auth/me' && account === undefined
      session.attempts.push({ key, account })
      if (!state.authenticated || !bootstrap && account !== state.user.id) return failure(401, 'unauthenticated')
      if (request.method() !== 'GET') {
        if (token !== session.token) return failure(403, 'invalid_csrf')
        session.writes.push({ key, account })
      }
      return typeof reply === 'function' ? reply(request) : reply
    }
  }
  for (const key of ['GET /api/v1/auth/me', 'GET /api/v1/library', 'GET /api/v1/lists', 'GET /api/v1/profile',
    'POST /api/v1/lists', 'PATCH /api/v1/profile', 'POST /api/v1/library']) privateRoute(key, api[key])
  privateRoute('GET /api/v1/tier-lists', () => ok({ boards: [], nextCursor: null }))
  privateRoute('POST /api/v1/tier-lists', () => failure(500, 'unexpected_creation'))
  privateRoute('POST /api/v1/auth/logout', () => {
    state.authenticated = false
    session.token += '-logout'
    return { status: 204 }
  })
  api['GET /api/v1/auth/csrf'] = async request => {
    expect(await request.headerValue('x-account-id')).toBeNull()
    session.tokenReads++
    return ok({ csrfToken: session.token })
  }
  api['POST /api/v1/auth/login'] = async request => {
    expect(await request.headerValue('x-account-id')).toBeNull()
    if (await request.headerValue('x-csrf-token') !== session.token) return failure(403, 'invalid_csrf')
    state.user = { ...(request.postDataJSON().email === accountB.email ? accountB : accountA) }
    state.authenticated = true
    session.token += '-login'
    return ok({ user: state.user })
  }
  return { state, records, accountA, session, privateRoute }
}

async function submitLogin(page, email) {
  await page.getByLabel('Email', { exact: true }).fill(email)
  await page.getByLabel('Password', { exact: true }).fill('fixture-password')
  await button(page, 'Login').click()
}

async function signInAsSecondAccount(context) {
  const other = await context.newPage()
  await other.goto('/profile')
  await expect(other.getByText('reader@example.test', { exact: true })).toBeVisible()
  await accountMenu(other).click()
  await logoutButton(other).click()
  await expect(other).toHaveURL('/')
  await other.goto('/login')
  await submitLogin(other, accountB.email)
  await expect(other).toHaveURL('/library')
  await other.close()
}

for (const flow of [
  { name: 'Custom List creation', path: '/lists', key: 'POST /api/v1/lists',
    async prepare(page) { await page.getByText('Create a list', { exact: true }).click(); await page.getByLabel('Title').fill('Private draft') },
    submit: page => button(page, 'Create list').click() },
  { name: 'Tier List creation', path: '/tier-lists/new', key: 'POST /api/v1/tier-lists', tier: true,
    prepare: page => page.getByLabel('Title', { exact: true }).fill('Private draft'),
    submit: page => button(page, 'Create Tier List').click() },
  { name: 'Profile Save', path: '/profile', key: 'PATCH /api/v1/profile',
    prepare: page => page.getByLabel('Display name', { exact: true }).fill('Private draft'),
    submit: page => button(page, 'Save profile changes').click() },
  { name: 'Logout', path: '/profile', key: 'POST /api/v1/auth/logout',
    async prepare(page) { await expect(page.getByText('reader@example.test', { exact: true })).toBeVisible() },
    async submit(page) { await accountMenu(page).click(); await logoutButton(page).click() } },
]) {
  test(`a stale tab cannot act on the second account through ${flow.name}`, async ({ context, page, sandbox }) => {
    test.skip(flow.tier && process.env.MYFUNLIST_UI_TEST_TIER_LISTS !== 'true', 'Tier Lists require the isolated test flag.')
    const { state, accountA, session } = sessionFixture(sandbox)
    await page.goto(flow.path)
    await flow.prepare(page)
    await signInAsSecondAccount(context)
    const accepted = session.writes.length
    await flow.submit(page)
    await expect(page.locator('.account-menu')).toHaveClass(/guest-account-menu/)
    if (flow.key.endsWith('/logout')) await expect(page).toHaveURL('/')
    expect(session.attempts.at(-1)).toEqual({ key: flow.key, account: accountA.id })
    expect(session.writes).toHaveLength(accepted)
    expect(state.user).toEqual({ ...accountB })
    expect(state.authenticated).toBe(true)
    await expect(page.getByText(accountB.displayName, { exact: true })).toHaveCount(0)
  })
}

test('a stale tab cannot load the next account’s Custom Lists', async ({ context, page, sandbox }) => {
  const { state, accountA, session } = sessionFixture(sandbox)
  await page.goto('/profile')
  await expect(page.getByText(accountA.email, { exact: true })).toBeVisible()
  await signInAsSecondAccount(context)
  state.lists[0].title = 'Second account private list'
  await page.getByRole('link', { name: 'Lists', exact: true }).filter({ visible: true }).click()
  await expect(page.getByRole('link', { name: 'Login', exact: true }).filter({ visible: true }).first()).toBeVisible()
  await expect(page.getByText('Second account private list', { exact: true })).toHaveCount(0)
  expect(session.attempts).toContainEqual({ key: 'GET /api/v1/lists', account: accountA.id })
  expect(state.authenticated).toBe(true)
})

test('a late private read is discarded after another concurrent read signs the stale tab out', async ({ context, page, sandbox }) => {
  const { state, accountA, session, privateRoute } = sessionFixture(sandbox)
  await page.goto('/profile')
  await expect(page.getByText(accountA.email, { exact: true })).toBeVisible()
  const readStarted = Promise.withResolvers()
  const releaseRead = Promise.withResolvers()
  privateRoute('GET /api/v1/profile/preview', () => {
    readStarted.resolve()
    return releaseRead.promise
  })
  const lateRead = page.evaluate(async () => {
    const { getProfilePreview } = await import('/src/services/publicProfiles.js')
    return getProfilePreview('lists').then(() => 'accepted', error => error.code)
  })
  await readStarted.promise
  await signInAsSecondAccount(context)
  await page.getByRole('link', { name: 'Lists', exact: true }).filter({ visible: true }).click()
  await expect(page.getByRole('link', { name: 'Login', exact: true }).filter({ visible: true }).first()).toBeVisible()
  releaseRead.resolve(ok({ profile: { displayName: accountA.displayName }, counts: {}, items: [] }))
  expect(await lateRead).toBe('stale_request')
  expect(session.attempts).toContainEqual({ key: 'GET /api/v1/profile/preview', account: accountA.id })
  expect(session.attempts).toContainEqual({ key: 'GET /api/v1/lists', account: accountA.id })
  expect(state.authenticated).toBe(true)
})

test('logout and guest login recover only on a second click after CSRF changes', async ({ page, sandbox }) => {
  const { state, session } = sessionFixture(sandbox)
  await page.goto('/profile')
  await expect(page.getByText(state.user.email, { exact: true })).toBeVisible()
  await page.evaluate(async () => (await import('/src/services/apiClient.js')).refreshCsrfToken())
  session.token = 'rotated-account-token'
  await accountMenu(page).click()
  await logoutButton(page).click()
  await expect(page.getByRole('banner').getByRole('alert')).toContainText('Your session changed. Please try again.')
  expect(session.tokenReads).toBe(1)
  expect(state.authenticated).toBe(true)
  await accountMenu(page).click()
  await logoutButton(page).click()
  await expect(page).toHaveURL('/')
  await expect.poll(() => state.authenticated).toBe(false)
  expect(session.tokenReads).toBe(2)
  expect(session.writes).toEqual([{ key: 'POST /api/v1/auth/logout', account: '101' }])

  await page.goto('/login')
  await expect(page.getByLabel('Email', { exact: true })).toBeVisible()
  await page.evaluate(async () => (await import('/src/services/apiClient.js')).refreshCsrfToken())
  session.token = 'rotated-guest-token'
  await submitLogin(page, accountB.email)
  await expect(page.locator('#login-error')).toContainText('Your session changed. Please try again.')
  expect(session.tokenReads).toBe(3)
  expect(state.authenticated).toBe(false)
  await button(page, 'Login').click()
  await expect(page).toHaveURL('/library')
  expect(session.tokenReads).toBe(4)
  expect(state.user.id).toBe(accountB.id)
})

test('a confirmed RAWG Add can finish while the Discover route changes during CSRF', async ({ page, sandbox }) => {
  const { state, records, session } = sessionFixture(sandbox)
  const media = records.game[4]
  const csrfStarted = Promise.withResolvers()
  const csrfResponse = Promise.withResolvers()
  sandbox.apiResponses['GET /api/v1/auth/csrf'] = request => {
    expect(request.headers()['x-account-id']).toBeUndefined()
    csrfStarted.resolve()
    return csrfResponse.promise
  }
  const results = sandbox.apiResponses['GET /api/v1/discover/game']
  sandbox.apiResponses['GET /api/v1/discover/game'] = request => {
    expect(request.headers()['x-account-id']).toBeUndefined()
    return results
  }
  await page.goto('/discover?type=game&q=fixture')
  await page.getByRole('button', { name: `Add to Library: ${media.title}` }).click()
  await csrfStarted.promise
  await page.getByRole('group', { name: 'Choose a discovery type' }).getByRole('button', { name: 'All', exact: true }).click()
  csrfResponse.resolve(ok({ csrfToken: session.token }))
  await expect.poll(() => state.library.some(entry => entry.media.sourceId === media.sourceId && entry.media.source === 'rawg')).toBe(true)
  expect(session.writes).toEqual([{ key: 'POST /api/v1/library', account: '101' }])
  await expect(page.getByText(/was added to your Library/)).toHaveCount(0)
})
