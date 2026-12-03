import { randomBytes, randomUUID } from 'node:crypto'
import { writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { check, fixturePng, origin, request } from './staging-tier-cover-http.mjs'

const marker = process.env.SMOKE_MARKER
const scratch = process.env.RUNNER_TEMP
const username = 'cover_' + marker + '_a'
const title = 'PR28 ' + marker + ' Tier cover'
const root = '/api/v1/tier-lists'
const tokenPattern = /^[a-f0-9]{64}$/
const coverPattern = /^[a-f0-9]{32}$/
const credentials = suffix => ({
  email: `release28-${marker}-${suffix}@example.test`,
  password: randomBytes(24).toString('hex'),
})

function client() {
  let cookie = ''
  let csrf = ''
  async function send(path, expected, { method = 'GET', body, token, revision, sendCsrf = true } = {}) {
    check(path.startsWith('/api/v1/'), 'Invalid staging API endpoint.')
    const headers = { Accept: 'application/json, image/png' }
    if (cookie) headers.Cookie = cookie
    if (csrf && method !== 'GET' && sendCsrf) headers['X-CSRF-Token'] = csrf
    if (token) headers['X-List-Share-Token'] = token
    if (revision !== undefined) headers['X-Tier-List-Revision'] = String(revision)
    if (body !== undefined) headers['Content-Type'] = Buffer.isBuffer(body) ? 'image/png' : 'application/json'
    const response = await request(origin + path, { method, headers, ...(body === undefined ? {}
      : { body: Buffer.isBuffer(body) ? body : JSON.stringify(body) }) })
    check([expected].flat().includes(response.status), `Unexpected HTTP ${response.status} for ${method}, expected ${expected}.`)
    for (const header of response.headers.getSetCookie()) {
      if (!header.startsWith('__Host-myfunlist_session=')) continue
      check(/;\s*Secure(?:;|$)/i.test(header) && /;\s*HttpOnly(?:;|$)/i.test(header)
        && /;\s*SameSite=Lax(?:;|$)/i.test(header), 'Staging session cookie protections are missing.')
      cookie = /Max-Age=0/i.test(header) ? '' : header.split(';', 1)[0]
    }
    const type = response.headers.get('content-type')
    let payload = {}
    if (type === 'image/png') payload = { png: Buffer.from(await response.arrayBuffer()) }
    else if (type?.includes('application/json')) payload = await response.json()
    else await response.body?.cancel()
    return { ...payload, status: response.status, headers: response.headers }
  }
  async function readCsrf() {
    csrf = (await send('/api/v1/auth/csrf', 200)).data.csrfToken
    check(tokenPattern.test(csrf), 'Invalid CSRF token.')
  }
  return {
    send,
    async authenticate(action, account) {
      await readCsrf()
      await send('/api/v1/auth/' + action, action === 'register' ? 201 : 200, { method: 'POST', body: account })
      await readCsrf()
    },
    async logout() {
      if (cookie && csrf) await send('/api/v1/auth/logout', 204, { method: 'POST' })
    },
  }
}

function noStore(reply) {
  check(/\bprivate\b/i.test(reply.headers.get('cache-control') ?? '')
    && /\bno-store\b/i.test(reply.headers.get('cache-control') ?? ''), 'Cover response may have been cached.')
}

function verifiedPng(reply, expected, guest = false) {
  noStore(reply)
  const values = name => (reply.headers.get(name) ?? '').toLowerCase().split(',').map(value => value.trim())
  const checks = {
    bytes: reply.png?.equals(expected) === true,
    mime: reply.headers.get('content-type') === 'image/png',
    noSniff: values('x-content-type-options').every(value => value === 'nosniff'),
    noIndex: values('x-robots-tag').includes('noindex'),
    sameOrigin: reply.headers.get('cross-origin-resource-policy') === 'same-origin',
    anonymousSession: !guest || reply.headers.getSetCookie().length === 0,
  }
  const mismatches = Object.keys(checks).filter(key => !checks[key])
  check(mismatches.length === 0, 'PNG verification failed for ' + mismatches.join(', ') + '.')
}

const guest = client()
const initialOwner = client()
const owner = client()
const other = client()
let step = 'validating the synthetic fixture scope'
try {
  check(/^[a-f0-9]{16}$/.test(marker ?? '') && scratch, 'Invalid synthetic run identity.')
  const account = credentials('a')
  await initialOwner.authenticate('register', account)
  await other.authenticate('register', credentials('b'))

  step = 'private upload, exact 1 MiB raw PHP body, CSRF, ownership and replayed owner reads'
  const { data: created } = await initialOwner.send(root, 201, { method: 'POST', body: { title } })
  check(/^[1-9][0-9]{0,19}$/.test(created.id) && created.coverId === null, 'Invalid new board.')
  writeFileSync(join(scratch, 'tier-cover-board'), created.id, { mode: 0o600 })
  const path = root + '/' + created.id
  const uploadPath = path + '/cover'
  const settings = '/api/v1/list-sharing/tier-lists/' + created.id
  const sharedRoot = '/api/v1/shared/tier-lists'
  const sharedCover = id => sharedRoot + '/cover/' + id
  const ownedCover = id => uploadPath + '/' + id
  const upload = (reader, revision, body, expected, options = {}) =>
    reader.send(uploadPath, expected, { method: 'PUT', revision, body, ...options })
  const firstPng = fixturePng(40)
  const fullPng = fixturePng(40, true)
  check(fullPng.length === 1048576, 'The fixture must exercise the exact configured byte limit.')
  await upload(guest, created.revision, firstPng, 401)
  await upload(initialOwner, created.revision, firstPng, 403, { sendCsrf: false })
  await upload(other, created.revision, firstPng, 404)
  const { data: first } = await upload(initialOwner, created.revision, fullPng, 200)
  check(coverPattern.test(first.coverId), 'Missing initial cover reference.')
  verifiedPng(await initialOwner.send(ownedCover(first.coverId), 200), firstPng)
  await guest.send(ownedCover(first.coverId), 401)
  await other.send(ownedCover(first.coverId), 404)
  noStore(await guest.send(sharedCover(first.coverId), 404, { token: '0'.repeat(64) }))
  check((await initialOwner.send(path, 200)).data.coverId === first.coverId, 'Reload lost the cover reference.')
  await initialOwner.logout()
  await owner.authenticate('login', account)
  check((await owner.send(root, 200)).data.boards.find(board => board.id === created.id)?.coverId === first.coverId,
    'Fresh login lost the cover reference.')
  verifiedPng(await owner.send(ownedCover(first.coverId), 200), firstPng)
  console.log('Exact 1 MiB upload, web-worker PNG validation, sanitized bytes, headers, refresh, fresh login, CSRF and account isolation passed.')

  step = 'revision preservation, stale upload rejection and replacement'
  const { allowedTypes, tiers, unranked, revision } = created
  const save = body => owner.send(path, 200, { method: 'PUT', body })
  const draft = { title, description: 'Synthetic cover verification', allowedTypes, tiers, unranked, revision }
  const { data: same } = await save(draft)
  check(same.revision === revision + 1 && same.coverId === first.coverId, 'An unchanged ranking lost its cover.')
  verifiedPng(await owner.send(ownedCover(first.coverId), 200), firstPng)
  const stale = await upload(owner, revision, firstPng, 409)
  check(stale.error?.code === 'revision_conflict', 'Stale upload did not report a revision conflict.')
  tiers[0].items.push({ source: 'custom', mediaType: 'book', sourceId: randomUUID(), title: 'Synthetic ranked book',
    year: 2026, artworkImage: null })
  const { data: changed } = await save({ ...draft, revision: same.revision })
  check(changed.revision === same.revision + 1 && changed.coverId === null, 'A ranking change kept its old cover.')
  await owner.send(ownedCover(first.coverId), 404)
  await upload(owner, same.revision, firstPng, 409)
  const nextPng = fixturePng(90)
  const { data: replacement } = await upload(owner, changed.revision, nextPng, 200)
  const cover = replacement.coverId
  check(coverPattern.test(cover) && cover !== first.coverId, 'Replacement cover identity did not change.')
  verifiedPng(await owner.send(ownedCover(cover), 200), nextPng)
  console.log('Unchanged ranking retained its cover. Ranking changes removed the old reference and stale revisions were rejected.')

  step = 'sharing permissions, discovery references, token rotation and revocation'
  const setVisibility = async (visibility, replaceLink = false) => {
    const reply = await owner.send(settings, 200, { method: 'PUT', body: { visibility, replaceLink } })
    const { shareToken } = reply.data
    check(reply.data.visibility === visibility && (visibility === 'private' ? shareToken === null : tokenPattern.test(shareToken)),
      'Unexpected sharing settings.')
    return shareToken
  }
  const profile = { displayName: 'Synthetic Cover Reader', username, visibility: 'public', biography: null, avatarUrl: null }
  await owner.send('/api/v1/profile', 200, { method: 'PATCH', body: profile })
  const discoveryPaths = [
    '/api/v1/community?' + new URLSearchParams({ kind: 'tier-lists', q: marker }),
    '/api/v1/public-profiles/' + username + '?kind=tier-lists',
  ]
  const checkDiscovery = async token => {
    for (const endpoint of discoveryPaths) {
      const response = await guest.send(endpoint, 200)
      noStore(response)
      const items = response.data.items.filter(item => item.title === title)
      check(token ? items.length === 1 && items[0].coverId === cover && items[0].shareToken === token : items.length === 0,
        'Public profile or Community cover reference was incorrect.')
    }
  }
  await checkDiscovery(null)
  const unlisted = await setVisibility('unlisted')
  verifiedPng(await guest.send(sharedCover(cover), 200, { token: unlisted }), nextPng, true)
  check((await guest.send(sharedRoot, 200, { token: unlisted })).data.coverId === cover, 'Unlisted shared board lacked its cover.')
  await checkDiscovery(null)
  const published = await setVisibility('public')
  await guest.send(sharedCover(cover), 404, { token: unlisted })
  verifiedPng(await guest.send(sharedCover(cover), 200, { token: published }), nextPng, true)
  await checkDiscovery(published)
  const rotated = await setVisibility('public', true)
  await guest.send(sharedCover(cover), 404, { token: published })
  verifiedPng(await guest.send(sharedCover(cover), 200, { token: rotated }), nextPng, true)
  await checkDiscovery(rotated)
  await setVisibility('private')
  await guest.send(sharedCover(cover), 404, { token: rotated })
  await checkDiscovery(null)
  verifiedPng(await owner.send(ownedCover(cover), 200), nextPng)
  console.log('Private, Unlisted and Public sharing, token replacement and revocation, and Community/profile references passed.')

  step = 'shared download rate budget and board deletion'
  const finalToken = await setVisibility('unlisted')
  let limited = false
  let temporaryFailures = 0
  const checkRateError = reply => {
    noStore(reply)
    check(reply.error?.code === 'rate_limited' && /^[1-9][0-9]*$/.test(reply.headers.get('retry-after') ?? ''),
      'Cover throttling did not return the application retry response.')
  }
  // Eén aanvraag tegelijk vermijdt gelijktijdige belasting van de gedeelde PHP-workers.
  for (let attempt = 0; attempt < 365; attempt++) {
    const reply = await guest.send(sharedCover(cover), [200, 429, 503], { token: finalToken })
    if (reply.status === 200) {
      verifiedPng(reply, nextPng, true)
    } else if (reply.status === 429) {
      checkRateError(reply)
      const signedIn = await owner.send(ownedCover(cover), [200, 429])
      if (signedIn.status === 429) { checkRateError(signedIn); limited = true; break }
      verifiedPng(signedIn, nextPng)
    } else {
      temporaryFailures++
      const source = reply.error?.code === 'service_unavailable' ? 'application' : 'hosting layer'
      console.log('Transient cover download HTTP 503 from ' + source + '.')
      check(temporaryFailures <= 3, 'Staging returned repeated 503 responses during the paced rate check.')
      await new Promise(resolve => setTimeout(resolve, 750))
    }
    await new Promise(resolve => setTimeout(resolve, 120))
  }
  check(limited, 'The shared cover download budget did not exhaust on both routes.')
  await owner.send(path, 204, { method: 'DELETE', body: { revision: changed.revision } })
  await owner.send(path, 404)
  await guest.send(sharedRoot, 404, { token: finalToken })
  console.log('Both HTTPS download routes exhausted the shared budget. Board deletion returned 204 and revoked the shared board link.')
} catch (error) {
  console.error(`Staging acceptance failed during ${step}. ${error.message}`)
  process.exitCode = 1
} finally {
  const ended = await Promise.allSettled([initialOwner.logout(), owner.logout(), other.logout()])
  if (ended.some(result => result.status === 'rejected')) {
    console.error('At least one synthetic session logout could not be verified.')
    process.exitCode = 1
  }
}
