import assert from 'node:assert/strict'
import { randomBytes, randomUUID } from 'node:crypto'

const base = 'https://lightcyan-snake-955164.hostingersite.com'
const marker = process.env.SMOKE_MARKER
assert.match(marker ?? '', /^[a-f0-9]{20}$/)
const username = 'p25_' + marker + '_a'
const newName = 'p25_' + marker + '_new'
const unavailableAvatar = 'https://ui-fixtures.invalid/missing-avatar.jpg'
const profilePath = '/api/v1/profile'
const previewPath = profilePath + '/preview'
const publicPath = '/api/v1/public-profiles/'
const biography = 'Synthetic release biography 📚\n<strong>Plain text</strong>'
const title = 'Synthetic profile release'
const tokenPattern = /^[a-f0-9]{64}$/
let step = 'prepare synthetic HTTPS probes'

function check(value, label) {
  if (!value) throw new Error(label)
}

function exactKeys(value, keys) {
  return Boolean(value) && Object.keys(value).sort().join(',') === [...keys].sort().join(',')
}

function client() {
  let cookie = ''
  let csrf = ''

  async function request(path, expected, { method = 'GET', body, share, sendCsrf = true, html = false } = {}) {
    check(path.startsWith('/') && !path.startsWith('//'), 'invalid relative endpoint')
    const headers = { Accept: html ? 'text/html' : 'application/json' }
    if (cookie) headers.Cookie = cookie
    if (csrf && sendCsrf && !['GET', 'HEAD'].includes(method)) headers['X-CSRF-Token'] = csrf
    if (share) headers['X-List-Share-Token'] = share
    if (body !== undefined) headers['Content-Type'] = 'application/json'
    const reply = await fetch(base + path, {
      method, headers, redirect: 'error', signal: AbortSignal.timeout(20000),
      ...(body === undefined ? {} : { body: JSON.stringify(body) }),
    })
    check(reply.status === expected, 'unexpected HTTP ' + reply.status + ', required ' + expected)
    for (const entry of reply.headers.getSetCookie()) {
      if (entry.startsWith('__Host-myfunlist_session=')) {
        check(/;\s*Secure(?:;|$)/i.test(entry) && /;\s*HttpOnly(?:;|$)/i.test(entry)
          && /;\s*SameSite=Lax(?:;|$)/i.test(entry), 'session cookie protections missing')
        cookie = /Max-Age=0/i.test(entry) ? '' : entry.split(';', 1)[0]
      }
    }
    const envelope = expected === 204 ? {} : html ? await reply.text() : await reply.json()
    return { data: envelope.data, error: envelope.error, html: html ? envelope : null, headers: reply.headers }
  }

  async function readCsrf() {
    const response = await request('/api/v1/auth/csrf', 200)
    check(tokenPattern.test(response.data.csrfToken), 'invalid CSRF token')
    csrf = response.data.csrfToken
  }

  async function register(suffix) {
    await readCsrf()
    const reply = await request('/api/v1/auth/register', 201, {
      method: 'POST', body: { email: 'release25-' + marker + '-' + suffix + '@example.test', password: randomBytes(24).toString('hex') },
    })
    check(typeof reply.data.user.id === 'string', 'synthetic registration has no user')
    await readCsrf()
  }

  async function logout() {
    if (cookie && csrf) await request('/api/v1/auth/logout', 204, { method: 'POST' })
  }
  return { request, register, logout }
}

function expectNoStore(response) {
  check(/(?:^|,)\s*no-store\s*(?:,|$)/i.test(response.headers.get('cache-control') ?? ''), 'no-store directive missing')
}

function checkProjection(response, handle, count, token, expectedTitle) {
  expectNoStore(response)
  check(response.headers.getSetCookie().length === 0, 'guest profile starts a session')
  const data = response.data
  check(exactKeys(data, ['profile', 'counts', 'tierListsEnabled', 'items', 'nextCursor'])
    && exactKeys(data.profile, ['username', 'displayName', 'biography', 'avatarUrl'])
    && exactKeys(data.counts, ['lists', 'tier-lists'])
    && data.profile.username === handle && data.profile.displayName === title && data.profile.biography === biography
    && data.profile.avatarUrl === unavailableAvatar && data.counts.lists === count && data.counts['tier-lists'] === count
    && data.tierListsEnabled === true && data.items.length === count && data.nextCursor === null, 'unexpected public profile projection')
  if (count) {
    const item = data.items[0]
    check(exactKeys(item, ['title', 'description', 'itemCount', 'shareToken', 'artwork', 'tierColors'])
      && item.title === expectedTitle && item.shareToken === token && item.artwork.length === 0, 'invalid public preview or sharing token')
  }
}

const owner = client()
const other = client()
const guest = client()
let passed = false
try {
  step = 'register two synthetic accounts and verify default privacy'
  await owner.register('a')
  await other.register('b')
  const initial = await owner.request(profilePath, 200)
  expectNoStore(initial)
  check(initial.data.publicProfile.visibility === 'private'
    && initial.data.publicProfile.username === null && initial.data.publicProfile.biography === null
    && initial.data.publicProfile.avatarUrl === null, 'new account does not default to Private')
  await guest.request(previewPath, 401)

  step = 'check username availability and save a Private profile'
  const path = profilePath + '/username-availability?username='
  const available = await owner.request(path + username.toUpperCase(), 200)
  expectNoStore(available)
  check(available.data.available === true && available.data.username === username, 'candidate not available in normalized form')
  const settings = {
    displayName: title, username: username.toUpperCase(), biography, avatarUrl: unavailableAvatar, visibility: 'private',
  }
  const save = (changes, expected = 200, sendCsrf = true) => owner.request(profilePath, expected,
    { method: 'PATCH', body: { ...settings, ...changes }, sendCsrf })
  await save({}, 403, false)
  await save({ avatarUrl: 'https://127.0.0.1/avatar' }, 422)
  const updated = await save({})
  expectNoStore(updated)
  check(updated.data.publicProfile.username === username && updated.data.publicProfile.biography === biography
    && updated.data.publicProfile.avatarUrl === unavailableAvatar, 'private save did not persist profile fields')
  check((await owner.request(path + username, 200)).data.available === true, 'owner availability rejected current username')
  check((await other.request(path + username.toUpperCase(), 200)).data.available === false, 'normalized duplicate marked available')
  const duplicate = await other.request(profilePath, 409, { method: 'PATCH', body: settings })
  check(duplicate.error.code === 'username_in_use'
    && (await other.request(profilePath, 200)).data.publicProfile.username === null, 'duplicate failed to preserve other account')
  const missing = await guest.request(publicPath + 'unclaimed_' + marker, 404)
  const hidden = await guest.request(publicPath + username, 404)
  expectNoStore(hidden)
  check(JSON.stringify(hidden.error) === JSON.stringify(missing.error), 'private profile and missing profile differ')

  step = 'create synthetic lists with all three visibilities'
  const shares = {}
  const titles = {}
  for (const kind of ['lists', 'tier-lists']) {
    shares[kind] = {}
    titles[kind] = {}
    for (const visibility of ['private', 'unlisted', 'public']) {
      const listTitle = 'Synthetic ' + kind + ' ' + visibility
      titles[kind][visibility] = listTitle
      const route = '/api/v1/' + kind
      const list = await owner.request(route, 201, { method: 'POST', body: { title: listTitle, description: 'Synthetic smoke fixture.' } })
      const id = list.data.id
      check(typeof id === 'string', 'fixture list has no ID')
      if (kind === 'tier-lists' && visibility === 'public') {
        const { title: name, description, allowedTypes, revision, tiers } = list.data
        const card = cardTitle => ({ source: 'custom', mediaType: 'book', sourceId: randomUUID(), title: cardTitle, year: 2026, artworkImage: null })
        tiers[0].items = [card('Synthetic ranked title')]
        const saved = await owner.request(route + '/' + id, 200, {
          method: 'PUT', body: { title: name, description, allowedTypes, revision, tiers, unranked: [card('Synthetic unranked title')] },
        })
        check(saved.data.tiers[0].items[0].title === 'Synthetic ranked title' && saved.data.unranked.length === 1, 'tier content did not persist')
      }
      if (visibility !== 'private') {
        const result = await owner.request('/api/v1/list-sharing/' + kind + '/' + id, 200, { method: 'PUT', body: { visibility } })
        check(tokenPattern.test(result.data.shareToken) && result.data.visibility === visibility, 'invalid sharing state')
        shares[kind][visibility] = result.data.shareToken
      }
    }
  }

  step = 'verify owner-only preview and publish public profile'
  for (const kind of ['lists', 'tier-lists']) {
    const result = await owner.request(previewPath + '?kind=' + kind, 200)
    expectNoStore(result)
    check(result.data.profile.username === username && result.data.counts.lists === 1 && result.data.counts['tier-lists'] === 1
      && result.data.items.length === 1 && result.data.items[0].shareToken === shares[kind].public, 'private preview contains unexpected lists')
  }
  check((await other.request(previewPath, 200)).data.counts.lists === 0, 'another account can preview the owner’s lists')
  await guest.request(publicPath + username, 404)
  await save({ visibility: 'public' })
  const spa = await guest.request('/u/' + username, 200, { html: true })
  check(spa.headers.get('content-type')?.includes('text/html') && /<script[^>]*type="module"/.test(spa.html), 'direct public URL is not a SPA response')
  for (const kind of ['lists', 'tier-lists']) {
    const response = await guest.request(publicPath + username + '?kind=' + kind, 200)
    checkProjection(response, username, 1, shares[kind].public, titles[kind].public)
    check(response.data.items[0].itemCount === (kind === 'tier-lists' ? 2 : 0), 'unexpected public item count')
    if (kind === 'tier-lists') check(response.data.items[0].tierColors[0] === 'Lime', 'tier colors missing')
  }
  console.log('Profile editing, CSRF, normalized availability and uniqueness, private preview, direct public URL, Public list projection and no-store passed.')
  console.log('Private and Unlisted lists are excluded from both profile projections. Unicode biography and HTTPS avatar validation passed.')

  step = 'verify username rename and returning to Private'
  const rename = await save({ username: newName, visibility: 'public' })
  check(rename.data.publicProfile.username === newName, 'rename failed')
  check((await guest.request(publicPath + username, 404)).error.code === 'profile_not_found', 'previous profile URL still resolves')
  checkProjection(await guest.request(publicPath + newName, 200), newName, 1, shares.lists.public, titles.lists.public)
  await save({ username: newName, visibility: 'private' })
  const backToPrivate = await guest.request(publicPath + newName, 404)
  expectNoStore(backToPrivate)
  check(backToPrivate.error.code === 'profile_not_found', 'private profile still visible')
  for (const kind of ['lists', 'tier-lists']) {
    for (const visibility of ['public', 'unlisted']) {
      const result = await guest.request('/api/v1/shared/' + kind, 200, { share: shares[kind][visibility] })
      expectNoStore(result)
      check(result.data.visibility === visibility && result.data.title === titles[kind][visibility], 'an existing sharing link changed')
      if (kind === 'tier-lists' && visibility === 'public') {
        check(result.data.tiers[0].items[0].title === 'Synthetic ranked title'
          && result.data.unranked[0].title === 'Synthetic unranked title', 'shared ranking content changed')
      }
    }
  }
  console.log('Username change and re-privatization invalidated old public routes. Public and Unlisted sharing links for both types still resolve.')
  passed = true
} catch (error) {
  const detail = typeof error.message === 'string' && /^[A-Za-z0-9 ,’.-]{1,95}$/.test(error.message)
    ? ' ' + error.message : ''
  console.error('HTTPS staging acceptance failed during ' + step + '.' + detail)
} finally {
  const logouts = await Promise.allSettled([owner.logout(), other.logout()])
  if (logouts.some(result => result.status !== 'fulfilled')) {
    console.error('One or more synthetic HTTPS sessions could not be logged out.')
    passed = false
  }
}
if (!passed) process.exitCode = 1
