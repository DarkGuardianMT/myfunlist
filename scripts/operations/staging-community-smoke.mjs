import { randomBytes, randomUUID } from 'node:crypto'
import { execFileSync } from 'node:child_process'
import { readFileSync } from 'node:fs'

const origin = 'https://lightcyan-snake-955164.hostingersite.com'
const marker = process.env.SMOKE_MARKER
if (!/^[a-f0-9]{16}$/.test(marker ?? '')) throw new Error('Invalid fixture marker.')
const tokens = /^[a-f0-9]{64}$/
const api = '/api/v1'
const handle = suffix => `mfl26_${marker}_${suffix}`
const name = suffix => `Community ${marker} ${suffix}`

function check(valid, message) {
  if (!valid) throw new Error(message)
}

function keys(object, fields) {
  return Boolean(object) && Object.keys(object).sort().join(',') === fields.split(' ').sort().join(',')
}

function client() {
  let cookie = ''
  let csrf = ''
  async function send(path, expected, { method = 'GET', body, shared, html = false } = {}) {
    check(path.startsWith('/') && !path.startsWith('//'), 'Invalid relative endpoint.')
    const headers = { Accept: html ? 'text/html' : 'application/json' }
    if (cookie) headers.Cookie = cookie
    if (csrf && method !== 'GET') headers['X-CSRF-Token'] = csrf
    if (body !== undefined) headers['Content-Type'] = 'application/json'
    if (shared) headers['X-List-Share-Token'] = shared
    const response = await fetch(origin + path, {
      method, headers, redirect: 'error', signal: AbortSignal.timeout(15000),
      ...(body === undefined ? {} : { body: JSON.stringify(body) }),
    })
    check(response.status === expected, `Unexpected HTTP ${response.status}, expected ${expected}.`)
    for (const value of response.headers.getSetCookie()) {
      if (!value.startsWith('__Host-myfunlist_session=')) continue
      check(/;\s*Secure(?:;|$)/i.test(value) && /;\s*HttpOnly(?:;|$)/i.test(value)
        && /;\s*SameSite=Lax(?:;|$)/i.test(value), 'Session cookie protection missing.')
      cookie = /Max-Age=0/i.test(value) ? '' : value.split(';', 1)[0]
    }
    const reply = response.status === 204 ? {} : html ? { html: await response.text() } : await response.json()
    return { ...reply, headers: response.headers }
  }
  async function readCsrf() {
    csrf = (await send(api + '/auth/csrf', 200)).data.csrfToken
    check(tokens.test(csrf), 'Invalid CSRF token.')
  }
  async function register(suffix) {
    await readCsrf()
    await send(api + '/auth/register', 201, { method: 'POST', body: {
      email: `release26-${marker}-${suffix}@example.test`, password: randomBytes(24).toString('hex'),
    } })
    await readCsrf()
  }
  return {
    send, register,
    logout: async () => { if (cookie && csrf) await send(api + '/auth/logout', 204, { method: 'POST' }) },
  }
}

const guest = client()
const owner = client()
const other = client()
const setProfileHttp = (actor, suffix, visibility, expected) => actor.send(api + '/profile', expected, { method: 'PATCH', body: {
  username: handle(suffix), displayName: name(suffix), visibility, biography: 'Synthetic Community biography.', avatarUrl: null,
} })
function writeFixture(...parameters) {
  const release = process.env.RELEASE_SHA
  check(/^[a-f0-9]{40}$/.test(release ?? '') && parameters.every(value => /^[a-z0-9-]+$/.test(value)),
    'Invalid scoped staging fixture arguments.')
  try {
    return execFileSync('ssh', ['-T', '-F', process.env.RUNNER_TEMP + '/staging-preflight/config', 'staging',
      'bash', '-s', '--', release, marker, ...parameters], {
      input: readFileSync('scripts/operations/staging-community-fixtures.sh'), stdio: ['pipe', 'pipe', 'ignore'],
      encoding: 'utf8', timeout: 20000,
    })
  } catch {
    throw new Error('The scoped staging fixture update failed.')
  }
}
const setProfile = (suffix, visibility) => writeFixture('profile', suffix, visibility)
const create = async (actor, kind, title, description = 'Synthetic release fixture.') =>
  (await actor.send(`${api}/${kind}`, 201, { method: 'POST', body: { title, description } })).data
function share(actor, kind, id, visibility, replaceLink = false) {
  const token = writeFixture('share', kind, id, visibility, replaceLink ? '1' : '0', actor === owner ? 'a' : 'b')
  check(visibility === 'private' ? token === '' : tokens.test(token), 'Unexpected synthetic sharing fixture token.')
  return token || null
}

async function shared(kind, token, status, title) {
  const response = await guest.send(`${api}/shared/${kind}`, status, { shared: token })
  check(/\bno-store\b/i.test(response.headers.get('cache-control') ?? ''), 'Shared response is cacheable.')
  if (status === 200) check(response.data.title === title, 'Shared link resolved to the wrong list.')
  return response
}

async function community(options = {}, expected = 200) {
  const query = { q: marker, ...options }
  const response = await guest.send(`${api}/community?${new URLSearchParams(query)}`, expected)
  check(/\bno-store\b/i.test(response.headers.get('cache-control') ?? '') && response.headers.getSetCookie().length === 0,
    'Community response is cacheable or issued an anonymous session.')
  if (expected !== 200) return response.error
  const { data } = response
  check(keys(data, 'items nextPage tierListsEnabled') && data.tierListsEnabled === true && Array.isArray(data.items)
    && data.items.length <= 12, 'Invalid Community page projection.')
  for (const item of data.items) {
    if (query.kind === 'people') {
      check(keys(item, 'username displayName biography avatarUrl counts') && keys(item.counts, 'lists tier-lists'),
        'People projection has extra or missing fields.')
    } else {
      check(keys(item, 'title description itemCount shareToken artwork tierColors owner')
        && keys(item.owner, 'username displayName') && tokens.test(item.shareToken)
        && item.artwork.every(art => keys(art, 'artworkImage mediaType title source')), 'List projection has extra or missing fields.')
    }
  }
  return data
}
const titles = async options => (await community(options)).items.map(item => item.title)

let step = 'direct anonymous route and empty fixture scope'
let passed = false
try {
  const route = await guest.send('/community', 200, { html: true })
  check(route.headers.get('content-type')?.includes('text/html') && /<script[^>]*type="module"/.test(route.html),
    'Direct Community URL did not return the application.')
  check((await community()).items.length === 0 && (await community({ kind: 'people' })).items.length === 0,
    'Synthetic release scope is not empty.')
  check((await community({ page: 0 }, 422)).code === 'validation_error', 'Invalid page was accepted.')

  step = 'registering the two synthetic accounts'
  await owner.register('a')
  await other.register('b')
  step = 'confirming the open Profile API regression before independent discovery checks'
  const profileFailure = await setProfileHttp(owner, 'a', 'private', 500)
  check(profileFailure.error.code === 'internal_error', 'Private profile save returned a different error.')
  console.log('Known blocker reproduced: the deployed Profile PATCH returns HTTP 500 on a synthetic account.')
  step = 'preparing Private synthetic profile fixtures through scoped staging SQL'
  setProfile('a', 'private')
  setProfile('b', 'private')
  step = 'creating Custom Lists and recording private Library tracking'
  const second = await create(owner, 'lists', name('Beta'))
  const first = await create(owner, 'lists', name('Alpha'), 'Quasar with 100%_Real!')
  const invisible = await create(other, 'lists', name('Other owner'))
  const privateList = await create(owner, 'lists', name('Private list'))
  const unlisted = await create(owner, 'lists', name('Unlisted list'))
  const book = await owner.send(api + '/library', 201, { method: 'POST', body: {
    media: { source: 'google-books', mediaType: 'book', sourceId: `release26-${marker}` },
  } })
  const entry = book.data.item.userMedia.id
  step = 'updating personal tracking and adding the stored book'
  await owner.send(`${api}/library/${entry}`, 200, { method: 'PATCH', body: { rating: 8.5, status: 'finished' } })
  await owner.send(`${api}/lists/${first.id}/items`, 201, { method: 'POST', body: { userMediaId: entry } })
  step = 'confirming the open sharing API regression before independent discovery checks'
  const shareFailure = await owner.send(`${api}/list-sharing/lists/${first.id}`, 500, {
    method: 'PUT', body: { visibility: 'public' },
  })
  check(shareFailure.error.code === 'internal_error', 'Custom List sharing returned a different error.')
  console.log('Known blocker reproduced: the deployed Custom List sharing PUT returns HTTP 500 on a synthetic list.')
  step = 'preparing scoped Custom List sharing fixtures for Private profile owners'
  const firstToken = await share(owner, 'lists', first.id, 'public')
  const invisibleToken = await share(other, 'lists', invisible.id, 'public')
  const unlistedToken = await share(owner, 'lists', unlisted.id, 'unlisted')
  const tier = await create(owner, 'tier-lists', name('Rankings'))
  const { title, description, allowedTypes, revision, tiers } = tier
  const custom = (mediaType, label) => ({ source: 'custom', mediaType, sourceId: randomUUID(), title: label, year: 2026, artworkImage: null })
  tiers[0].items = [custom('book', 'Synthetic ranked book')]
  step = 'saving ranked and Unranked custom media'
  await owner.send(`${api}/tier-lists/${tier.id}`, 200, { method: 'PUT', body: {
    title, description, allowedTypes, revision, tiers, unranked: [custom('movie', 'Synthetic unranked movie')],
  } })
  step = 'confirming Tier List sharing error and checking discovery under Private profiles'
  const tierFailure = await owner.send(`${api}/list-sharing/tier-lists/${tier.id}`, 500, {
    method: 'PUT', body: { visibility: 'public' },
  })
  check(tierFailure.error.code === 'internal_error', 'Tier List sharing returned a different error.')
  console.log('Known blocker reproduced: the deployed Tier List sharing PUT returns HTTP 500 on a synthetic board.')
  const tierToken = await share(owner, 'tier-lists', tier.id, 'public')
  check((await community()).items.length === 0 && (await community({ kind: 'tier-lists' })).items.length === 0
    && (await community({ kind: 'people' })).items.length === 0, 'Private profiles or their lists are discoverable.')
  step = 'reading share links under Private profiles'
  await shared('lists', firstToken, 200, first.title)
  await shared('lists', invisibleToken, 200, invisible.title)
  await shared('tier-lists', tierToken, 200, tier.title)

  step = 'publication, search, projections and media filters'
  setProfile('a', 'public')
  const secondToken = await share(owner, 'lists', second.id, 'public')
  const newest = await titles({ sort: 'newest' })
  check(newest.join() === [second.title, first.title].join() && !newest.includes(privateList.title)
    && !newest.includes(unlisted.title) && !newest.includes(invisible.title), 'Visibility or publication order was wrong.')
  const profiles = (await community({ kind: 'people', q: handle('a').toUpperCase() })).items
  check(profiles.length === 1 && profiles[0].username === handle('a') && profiles[0].counts.lists === 2
    && profiles[0].counts['tier-lists'] === 1, 'Incorrect Public People profile or eligible counts.')
  check((await titles({ q: 'qUaSaR' }))[0] === first.title
    && (await titles({ q: '100%_real!' }))[0] === first.title
    && (await titles({ q: '100%real!' })).length === 0
    && (await titles({ q: handle('a') })).length === 2
    && (await titles({ q: `release26-${marker}-a@example.test` })).length === 0,
    'Search field matching or privacy was wrong.')
  const customResults = (await community({ media: 'book' })).items
  check(customResults.length === 1 && customResults[0].title === first.title && customResults[0].itemCount === 1
    && (await titles({ media: 'movie' })).length === 0, 'Custom List media filtering was wrong.')
  for (const media of ['book', 'movie']) {
    const results = (await community({ kind: 'tier-lists', media })).items
    check(results.length === 1 && results[0].title === tier.title && results[0].itemCount === 2
      && results[0].tierColors[0] === 'Lime', 'Saved Tier List filtering or preview was wrong.')
  }
  check((await titles({ kind: 'tier-lists', media: 'game' })).length === 0, 'An allowed but absent media type matched.')
  console.log('Anonymous Community and all three sections passed, including visibility, no-store, exact projections and stored-media filtering.')

  step = 'sorting and deterministic pagination'
  for (let index = 0; index < 11; index++) {
    const list = await create(owner, 'lists', name(`Page ${String(index).padStart(2, '0')}`))
    await share(owner, 'lists', list.id, 'public')
  }
  const pageOne = await community({ sort: 'name' })
  const pageTwo = await community({ sort: 'name', page: pageOne.nextPage })
  const paged = [...pageOne.items, ...pageTwo.items].map(item => item.title)
  check(pageOne.items.length === 12 && pageOne.nextPage === 2 && pageTwo.items.length === 1 && pageTwo.nextPage === null
    && paged[0] === first.title && paged[1] === second.title && new Set(paged).size === 13, 'Pagination or Name A–Z order was wrong.')
  await owner.send(`${api}/lists/${first.id}`, 200, { method: 'PATCH', body: { title: first.title + ' updated' } })
  const updatedTitle = first.title + ' updated'
  check((await titles({ sort: 'updated' }))[0] === updatedTitle
    && (await titles({ q: second.title, sort: 'relevance' }))[0] === second.title, 'Recently updated or Relevance was wrong.')
  const replacement = await share(owner, 'lists', first.id, 'public', true)
  check(replacement !== firstToken && (await community({ q: updatedTitle })).items[0]?.shareToken === replacement
    && (await titles({ sort: 'newest' }))[0] !== updatedTitle, 'Link replacement changed publication order or left a stale token.')
  await shared('lists', firstToken, 404)
  await shared('lists', replacement, 200, updatedTitle)
  console.log('Name, update and relevance sorting, 12-result pagination and current sharing tokens passed.')

  step = 'list transitions, username changes and republication'
  const returnedUnlisted = await share(owner, 'lists', first.id, 'unlisted')
  check((await titles({ q: updatedTitle })).length === 0, 'Unlisted list remained discoverable.')
  await shared('lists', returnedUnlisted, 200, updatedTitle)
  const republished = await share(owner, 'lists', first.id, 'public')
  check((await titles({ sort: 'newest' }))[0] === updatedTitle, 'Republished list did not move to Newest.')
  setProfile('new', 'public')
  check((await community({ q: updatedTitle })).items[0]?.owner.username === handle('new'), 'Owner identity remained stale.')
  await guest.send(`${api}/public-profiles/${handle('a')}`, 404)
  await guest.send(`${api}/public-profiles/${handle('new')}`, 200)
  setProfile('new', 'private')
  check((await community()).items.length === 0 && (await community({ kind: 'tier-lists' })).items.length === 0
    && (await community({ kind: 'people' })).items.length === 0, 'Profile privatization left discoverable results.')
  await shared('lists', republished, 200, updatedTitle)
  await shared('lists', secondToken, 200, second.title)
  await shared('lists', unlistedToken, 200, unlisted.title)
  await shared('tier-lists', tierToken, 200, tier.title)
  setProfile('b', 'public')
  setProfile('new', 'public')
  check((await community({ kind: 'people', sort: 'newest' })).items.map(item => item.username).join()
    === [handle('new'), handle('b')].join(), 'Re-enabled profile did not receive a new publication date.')
  await share(owner, 'tier-lists', tier.id, 'private')
  check((await community({ kind: 'tier-lists' })).items.length === 0, 'Private Tier List remained discoverable.')
  await shared('tier-lists', tierToken, 404)
  console.log('Discovery reflected scoped synthetic profile and list transitions, republication and independent sharing links.')
  passed = true
} catch (error) {
  const reason = /^[A-Za-z0-9 ,.–]+$/.test(error?.message ?? '') ? ' ' + error.message : ''
  console.error(`Staging Community acceptance failed during ${step}.${reason}`)
} finally {
  const logout = await Promise.allSettled([owner.logout(), other.logout()])
  if (logout.some(result => result.status !== 'fulfilled')) {
    console.error('A synthetic session could not be logged out.')
    passed = false
  }
}
if (!passed) process.exitCode = 1
