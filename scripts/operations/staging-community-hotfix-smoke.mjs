import { execFileSync } from 'node:child_process'
import { randomBytes, randomUUID } from 'node:crypto'
import { readFileSync } from 'node:fs'
import { isDeepStrictEqual } from 'node:util'

const origin = 'https://lightcyan-snake-955164.hostingersite.com'
const marker = process.env.SMOKE_MARKER
const release = process.env.RELEASE_SHA
const tokenPattern = /^[a-f0-9]{64}$/
const idPattern = /^[1-9][0-9]{0,19}$/
const profilePath = '/api/v1/profile'
const kinds = ['lists', 'tier-lists']
const handle = suffix => `hotfix_${marker}_${suffix}`

function check(valid, message) {
  if (!valid) throw new Error(message)
}

check(/^[a-f0-9]{16}$/.test(marker ?? '') && /^[a-f0-9]{40}$/.test(release ?? ''), 'Invalid synthetic run identity.')

function keys(object, fields) {
  return Boolean(object) && isDeepStrictEqual(Object.keys(object).sort(), fields.split(' ').sort())
}

function client() {
  let cookie = ''
  let csrf = ''
  async function send(path, expected, { method = 'GET', body, token, html = false, sendCsrf = true } = {}) {
    check(path.startsWith('/') && !path.startsWith('//'), 'Invalid relative endpoint.')
    const headers = { Accept: html ? 'text/html' : 'application/json' }
    if (cookie) headers.Cookie = cookie
    if (sendCsrf && csrf && method !== 'GET') headers['X-CSRF-Token'] = csrf
    if (body !== undefined) headers['Content-Type'] = 'application/json'
    if (token) headers['X-List-Share-Token'] = token
    const response = await fetch(origin + path, { method, headers, redirect: 'error', signal: AbortSignal.timeout(15000),
      ...(body === undefined ? {} : { body: JSON.stringify(body) }) })
    check(response.status === expected, `Unexpected HTTP ${response.status}, expected ${expected}.`)
    for (const header of response.headers.getSetCookie()) {
      if (!header.startsWith('__Host-myfunlist_session=')) continue
      check(/;\s*Secure(?:;|$)/i.test(header) && /;\s*HttpOnly(?:;|$)/i.test(header)
        && /;\s*SameSite=Lax(?:;|$)/i.test(header), 'Stage session cookie protections are missing.')
      cookie = /Max-Age=0/i.test(header) ? '' : header.split(';', 1)[0]
    }
    const envelope = expected === 204 ? {} : html ? { html: await response.text() } : await response.json()
    return { ...envelope, headers: response.headers }
  }
  async function readCsrf() {
    csrf = (await send('/api/v1/auth/csrf', 200)).data.csrfToken
    check(tokenPattern.test(csrf), 'Invalid CSRF token.')
  }
  return {
    send,
    async register(suffix) {
      await readCsrf()
      await send('/api/v1/auth/register', 201, { method: 'POST', body: {
        email: `release27-${marker}-${suffix}@example.test`, password: randomBytes(24).toString('hex'),
      } })
      await readCsrf()
    },
    async logout() {
      if (cookie && csrf) await send('/api/v1/auth/logout', 204, { method: 'POST' })
    },
  }
}

const guest = client()
const unauthenticated = client()
const owner = client()
const other = client()
const boardFor = {}
const shareTokens = {}
const noDates = { published: null, edited: null }
const datePattern = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/
const pathFor = kind => '/api/v1/' + kind + '/' + boardFor[kind]
const settingsFor = kind => '/api/v1/list-sharing/' + kind + '/' + boardFor[kind]
const titleFor = kind => `PR27 ${marker} ${kind}`
const profileSettings = {
  displayName: 'Synthetic Community reader', username: handle('a'), biography: 'Café shelf 📚',
  avatarUrl: 'https://ui-fixtures.invalid/avatar.jpg', visibility: 'private',
}
const save = (changes = {}, status = 200) =>
  owner.send(profilePath, status, { method: 'PATCH', body: { ...profileSettings, ...changes } })

function noStore(reply) {
  check(/\bno-store\b/i.test(reply.headers.get('cache-control') ?? '') && reply.headers.getSetCookie().length === 0,
    'Anonymous public response cached or started a session.')
}

async function shared(kind, token, expected, visibility) {
  const reply = await guest.send('/api/v1/shared/' + kind, expected, { token })
  noStore(reply)
  if (expected !== 200) return
  const fields = kind === 'lists' ? 'visibility title description items' : 'visibility title description tiers unranked'
  check(keys(reply.data, fields) && reply.data.title === titleFor(kind) && reply.data.visibility === visibility,
    'Shared page projection was incorrect.')
  if (kind === 'tier-lists') {
    const { tiers, unranked } = reply.data
    const cardFields = 'title mediaType source artworkImage year'
    check(tiers[0]?.items[0]?.title === 'Synthetic ranked book' && unranked[0]?.title === 'Synthetic unranked film'
      && keys(tiers[0].items[0], cardFields) && keys(unranked[0], cardFields), 'Shared board order or privacy projection changed.')
  }
}

async function transition(visibility, replaceLink = false) {
  for (const kind of kinds) {
    const old = shareTokens[kind]
    const { data } = await owner.send(settingsFor(kind), 200, { method: 'PUT', body: { visibility, replaceLink } })
    check(data.visibility === visibility && (visibility === 'private' ? data.shareToken === null : tokenPattern.test(data.shareToken)),
      'Invalid sharing state.')
    check(isDeepStrictEqual((await owner.send(settingsFor(kind), 200)).data, data), 'Saved sharing settings did not persist.')
    shareTokens[kind] = data.shareToken
    if (old) await shared(kind, old, 404)
    if (data.shareToken) await shared(kind, data.shareToken, 200, visibility)
  }
}

async function discovery(publicProfile, visible, username = handle('a')) {
  for (const kind of [...kinds, 'people']) {
    const reply = await guest.send('/api/v1/community?' + new URLSearchParams({ kind, q: marker }), 200)
    noStore(reply)
    const { items, tierListsEnabled, nextPage } = reply.data
    check(tierListsEnabled === true && nextPage === null && Array.isArray(items), 'Community response was invalid.')
    if (kind === 'people') {
      check(items.length === (publicProfile ? 1 : 0), 'Community People exposed an ineligible profile.')
      if (publicProfile) {
        check(keys(items[0], 'username displayName biography avatarUrl counts') && items[0].username === username
          && isDeepStrictEqual(items[0].counts, { lists: Number(visible), 'tier-lists': Number(visible) }), 'Community public profile or counts were wrong.')
      }
    } else {
      check(items.length === (visible ? 1 : 0), 'Community exposed an ineligible list or hid an eligible one.')
      if (visible) {
        const [item] = items
        check(keys(item, 'title description itemCount shareToken artwork tierColors owner')
          && keys(item.owner, 'username displayName') && item.owner.username === username
          && item.shareToken === shareTokens[kind] && item.title === titleFor(kind), 'Community card identity, token or privacy projection was wrong.')
      }
    }
  }
}

function timestamps() {
  try {
    const args = ['-T', '-F', process.env.RUNNER_TEMP + '/staging-preflight/config', 'staging',
      'bash', '-s', '--', release, marker, 'snapshot', ...kinds.map(kind => boardFor[kind])]
    check(kinds.every(kind => idPattern.test(boardFor[kind])), 'Missing timestamp fixture IDs.')
    return JSON.parse(execFileSync('ssh', args, { input: readFileSync('scripts/operations/staging-community-hotfix-fixtures.sh'),
      stdio: ['pipe', 'pipe', 'ignore'], encoding: 'utf8', timeout: 20000 }))
  } catch {
    throw new Error('Read-only timestamp verification failed.')
  }
}

function verifyListDates(dates, expected = null) {
  for (const kind of kinds) {
    const key = kind === 'lists' ? 'lists' : 'tier_lists'
    check(expected ? datePattern.test(dates[key]) && dates[key] > expected[key] : dates[key] === null,
      'List publication timestamp was incorrect.')
  }
}

let step = 'direct anonymous Community route'
let passed = false
try {
  const spa = await guest.send('/community', 200, { html: true })
  check(spa.headers.get('content-type')?.includes('text/html') && /<script[^>]*type="module"/.test(spa.html),
    'Direct Community URL did not return the application.')
  await discovery(false, false)

  step = 'registering and saving both Private profiles'
  await owner.register('a')
  await other.register('b')
  check((await save()).data.publicProfile.visibility === 'private', 'Private profile did not save.')
  await other.send(profilePath, 200, { method: 'PATCH', body: { ...profileSettings, username: handle('b') } })
  await unauthenticated.send(profilePath, 401, { method: 'PATCH', body: profileSettings })
  await owner.send(profilePath, 403, { method: 'PATCH', body: profileSettings, sendCsrf: false })
  await other.send(profilePath, 409, { method: 'PATCH', body: profileSettings })
  await discovery(false, false)

  step = 'creating Custom Lists and a populated Tier List through the API'
  for (const kind of kinds) {
    const { data } = await owner.send('/api/v1/' + kind, 201, { method: 'POST', body: { title: titleFor(kind) } })
    boardFor[kind] = data.id
    check(idPattern.test(data.id), 'Fixture list ID was invalid.')
    if (kind === 'tier-lists') {
      const { title, description, allowedTypes, revision, tiers } = data
      const custom = (mediaType, title) => ({ source: 'custom', mediaType, title, sourceId: randomUUID(), year: 2026, artworkImage: null })
      tiers[0].items = [custom('book', 'Synthetic ranked book')]
      await owner.send(pathFor(kind), 200, { method: 'PUT', body: {
        title, description, allowedTypes, revision, tiers, unranked: [custom('movie', 'Synthetic unranked film')],
      } })
    }
    await other.send(settingsFor(kind), 404, { method: 'PUT', body: { visibility: 'public' } })
    await unauthenticated.send(settingsFor(kind), 401, { method: 'PUT', body: { visibility: 'public' } })
    await owner.send(settingsFor(kind), 403, { method: 'PUT', body: { visibility: 'public' }, sendCsrf: false })
    check(isDeepStrictEqual((await owner.send(settingsFor(kind), 200)).data, { visibility: 'private', shareToken: null }),
      'New list sharing settings were incorrect.')
  }
  const original = Object.fromEntries(await Promise.all(kinds.map(async kind => [kind, (await owner.send(pathFor(kind), 200)).data])))
  const initialDates = timestamps()
  check(isDeepStrictEqual(initialDates.profile, noDates), 'Private profile unexpectedly has publication dates.')
  verifyListDates(initialDates)

  step = 'Private to Unlisted to Public while the owner remains Private'
  await transition('unlisted')
  verifyListDates(timestamps())
  await discovery(false, false)
  const initialLink = shareTokens.lists
  await unauthenticated.send(pathFor('lists'), 401, { token: initialLink })
  await other.send(pathFor('lists'), 404, { token: initialLink })
  await transition('public')
  const firstDates = timestamps()
  for (const key of ['lists', 'tier_lists']) check(datePattern.test(firstDates[key]), 'First list publication was missing.')
  check(isDeepStrictEqual(firstDates.profile, noDates), 'List publication changed the profile dates.')
  await discovery(false, false)
  console.log('Private profile saves, visibility settings, anonymous sharing, ownership and CSRF protections passed.')

  step = 'publishing the profile and checking public profile timestamps'
  const publicSettings = { visibility: 'public' }
  check((await save(publicSettings)).data.publicProfile.visibility === 'public', 'Public profile did not save.')
  const firstPublic = timestamps()
  check(datePattern.test(firstPublic.profile.published) && firstPublic.profile.published === firstPublic.profile.edited
    && firstPublic.profile.published > firstDates.lists && firstPublic.profile.published > firstDates.tier_lists
    && firstPublic.lists === firstDates.lists && firstPublic.tier_lists === firstDates.tier_lists, 'Initial profile dates were wrong.')
  await discovery(true, true)
  const publicPath = '/api/v1/public-profiles/' + handle('a')
  const publicReply = await guest.send(publicPath, 200)
  noStore(publicReply)
  check(keys(publicReply.data.profile, 'username displayName biography avatarUrl'), 'Public profile exposed unexpected fields.')
  await save(publicSettings)
  check(isDeepStrictEqual(timestamps(), firstPublic), 'An identical profile save changed timestamps.')
  await save({ ...publicSettings, username: handle('new'), biography: 'CAFÉ shelf 📚' })
  const renamed = timestamps()
  check(renamed.profile.edited > firstPublic.profile.edited && renamed.profile.published === firstPublic.profile.published,
    'Public username and biography edit moved publication or missed the edit date.')
  noStore(await guest.send(publicPath, 404))
  noStore(await guest.send('/api/v1/public-profiles/' + handle('new'), 200))
  await owner.send(profilePath, 200, { method: 'PATCH', body: { displayName: 'Synthetic Community Reader' } })
  const afterLegacy = timestamps()
  check(afterLegacy.profile.published === renamed.profile.published && afterLegacy.profile.edited > renamed.profile.edited,
    'Legacy display name change did not update only the edit date.')
  await discovery(true, true, handle('new'))
  console.log('Public profile save, identical save, username and biography changes, legacy display name and Community projection passed.')

  step = 'replacing Public links and checking publication dates'
  await transition('public', true)
  check(isDeepStrictEqual(timestamps(), afterLegacy), 'Public link replacement changed publication dates.')
  await discovery(true, true, handle('new'))

  step = 'Public to Unlisted to Private for both list types'
  await transition('unlisted')
  verifyListDates(timestamps())
  await discovery(true, false, handle('new'))
  await transition('unlisted', true)
  verifyListDates(timestamps())
  await transition('private')
  verifyListDates(timestamps())
  await discovery(true, false, handle('new'))

  step = 'republishing the lists and making the owner profile Private'
  await transition('public')
  const republished = timestamps()
  verifyListDates(republished, firstDates)
  await discovery(true, true, handle('new'))
  const latestProfile = { username: handle('new'), biography: 'CAFÉ shelf 📚', displayName: 'Synthetic Community Reader' }
  await save({ ...latestProfile, visibility: 'private' })
  check(isDeepStrictEqual(timestamps(), { ...republished, profile: noDates }), 'Private profile left dates or altered list publication.')
  await discovery(false, false)
  for (const kind of kinds) await shared(kind, shareTokens[kind], 200, 'public')

  step = 'republishing the profile and changing both Public lists directly to Private'
  await save({ ...latestProfile, visibility: 'public' })
  const lastPublic = timestamps()
  check(lastPublic.profile.published > firstPublic.profile.published && lastPublic.profile.edited === lastPublic.profile.published,
    'Republishing the profile did not start a new publication period.')
  await discovery(true, true, handle('new'))
  await transition('private')
  verifyListDates(timestamps())
  await discovery(true, false, handle('new'))
  for (const kind of kinds) check(isDeepStrictEqual((await owner.send(pathFor(kind), 200)).data, original[kind]),
    'Sharing changed owned content, timestamps or ordering.')
  console.log('All six directed list visibility transitions, Public and Unlisted token replacement, revocation, timestamps and live discovery passed.')
  console.log('Sharing remained available when the owner profile was Private and preserved the original list and board content.')
  passed = true
} catch (error) {
  const reason = /^[A-Za-z0-9 ,.–]+$/.test(error?.message ?? '') ? ' ' + error.message : ''
  console.error(`Staging Community hotfix acceptance failed during ${step}.${reason}`)
} finally {
  const logouts = await Promise.allSettled([owner.logout(), other.logout()])
  if (logouts.some(result => result.status !== 'fulfilled')) {
    console.error('A synthetic session could not be logged out.')
    passed = false
  }
}
if (!passed) process.exitCode = 1
