import { randomBytes, randomUUID } from 'node:crypto'
import { readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const origin = 'https://lightcyan-snake-955164.hostingersite.com'
const root = '/api/v1'
const fixturePath = join(process.env.RUNNER_TEMP, 'custom-media-fixture.json')
const providerPath = join(process.env.RUNNER_TEMP, 'custom-media-provider.json')
const sameIdentity = (card, identity) => card?.source === identity.source
  && card.mediaType === identity.mediaType && card.sourceId === identity.sourceId
const invariant = (condition, message) => { if (!condition) throw new Error(message) }

function session() {
  const cookies = new Map()
  let csrf
  async function request(path, expected, method = 'GET', body) {
    const headers = { Accept: 'application/json' }
    if (cookies.size) headers.Cookie = [...cookies].map(([key, value]) => key + '=' + value).join('; ')
    if (csrf && method !== 'GET') headers['X-CSRF-Token'] = csrf
    if (body !== undefined) headers['Content-Type'] = 'application/json'
    const response = await fetch(origin + root + path, {
      method, headers, body: body === undefined ? undefined : JSON.stringify(body),
      redirect: 'error', signal: AbortSignal.timeout(12000),
    })
    for (const token of response.headers.getSetCookie()) {
      const pair = /^([^=;]+)=([^;]*)/.exec(token)
      if (pair && pair[2]) cookies.set(pair[1], pair[2])
      else if (pair) cookies.delete(pair[1])
    }
    invariant(response.status === expected, 'Unexpected status from the staging API.')
    if (expected === 204) return null
    const json = await response.json()
    return expected >= 400 ? json.error : json.data
  }
  async function refreshToken() {
    csrf = (await request('/auth/csrf', 200)).csrfToken
    invariant(typeof csrf === 'string' && /^[a-f0-9]{64}$/.test(csrf), 'Invalid CSRF response.')
  }
  return {
    request,
    async authenticate(operation, fixture, expected) {
      await refreshToken()
      const result = await request('/auth/' + operation, expected, 'POST', fixture)
      await refreshToken()
      return result?.user
    },
    async logout() { if (cookies.size && csrf) await request('/auth/logout', 204, 'POST') },
  }
}

async function publicAsset(path) {
  const response = await fetch(origin + path, { redirect: 'error', signal: AbortSignal.timeout(12000) })
  invariant(response.ok, 'Deployed frontend asset could not be loaded.')
  return response.text()
}

async function run() {
  let phase = 'frontend gate'
  let first
  let second
  let firstLoggedOut = false
  try {
    const html = await publicAsset('/tier-lists')
    const shell = html.match(/\/assets\/index-[A-Za-z0-9_-]+\.js/)?.[0]
    invariant(shell, 'Missing staging entry asset.')
    const bundle = (await publicAsset(shell)).match(/TierListsView-[A-Za-z0-9_-]+\.js/)?.[0]
    invariant(bundle, 'Tier Lists frontend gate is disabled.')
    const tierUi = await publicAsset('/assets/' + bundle)
    invariant(tierUi.includes('Manual Add') && tierUi.includes('Edit custom media'), 'Custom media UI is missing from the deployed bundle.')
    console.log('Enabled staging frontend serves the Manual Add and metadata editor bundle.')

    phase = 'anonymous gate and synthetic authentication'
    const fixture = JSON.parse(readFileSync(fixturePath, 'utf8'))
    const provider = JSON.parse(readFileSync(providerPath, 'utf8'))
    invariant((await session().request('/tier-lists', 401))?.code === 'unauthenticated', 'Tier Lists authentication is unavailable.')
    const candidate = session()
    // Onzekere registratie kan al opgeslagen zijn; de server controleert het synthetische wachtwoord bij opruimen.
    const user = await candidate.authenticate('register', fixture, 201)
    first = candidate
    invariant(user?.email === fixture.email && typeof user.id === 'string', 'Synthetic registration returned an invalid account.')

    phase = 'empty synthetic Library'
    invariant((await first.request('/library', 200)).length === 0, 'Synthetic Library is not empty.')
    phase = 'existing provider Library add'
    const library = (await first.request('/library', 201, 'POST', { media: provider })).item
    const libraryId = library?.userMedia?.id
    invariant(sameIdentity(library?.media, provider) && typeof libraryId === 'string', 'Existing provider media did not enter the Library.')
    phase = 'board creation and existing provider preparation'
    const path = '/tier-lists'
    const board = await first.request(path, 201, 'POST', { title: 'Release 007 smoke', allowedTypes: ['movie', 'tv', 'book', 'game'] })
    invariant(/^[1-9][0-9]*$/.test(board?.id) && board.revision === 1, 'Board creation failed.')
    const boardPath = path + '/' + board.id
    const prepared = await first.request(boardPath + '/media/prepare', 200, 'POST', provider)
    invariant(sameIdentity(prepared, provider), 'Existing provider media preparation failed.')
    console.log('Existing provider media could be prepared for Tier Lists and added to the synthetic Library.')

    phase = 'manual custom media Save'
    const custom = { source: 'custom', mediaType: 'book', sourceId: randomUUID(), title: 'Release fixture web novel', year: 2024,
      artworkImage: 'https://example.invalid/releases/007-cover.png' }
    const draft = current => ({ title: current.title, description: current.description, allowedTypes: current.allowedTypes,
      revision: current.revision, tiers: current.tiers.map(({ key, name, color }) => ({ key, name, color, items: [] })), unranked: [] })
    const initial = draft(board)
    initial.unranked = [custom, provider]
    const saved = await first.request(boardPath, 200, 'PUT', initial)
    invariant(saved.revision === 2 && sameIdentity(saved.unranked[0], custom) && sameIdentity(saved.unranked[1], provider)
      && saved.unranked[0].title === custom.title && saved.unranked[0].year === custom.year
      && saved.unranked[0].artworkImage === custom.artworkImage, 'The custom media and provider order did not persist.')
    await first.logout()
    firstLoggedOut = true

    phase = 'fresh session reload and metadata editing'
    const renewed = session()
    invariant((await renewed.authenticate('login', fixture, 200))?.id === user.id, 'Fresh login returned a different account.')
    second = renewed
    const reloaded = await second.request(boardPath, 200)
    invariant(reloaded.revision === 2 && reloaded.unranked[0].sourceId === custom.sourceId
      && reloaded.unranked[0].title === custom.title && sameIdentity(reloaded.unranked[1], provider), 'Fresh session reload did not restore the mixed board.')
    const update = draft(reloaded)
    const edited = { ...custom, title: 'Release fixture edited TV adaptation', mediaType: 'tv', year: 2025, artworkImage: null }
    update.tiers[0].items = [provider, edited]
    const moved = await second.request(boardPath, 200, 'PUT', update)
    const ranked = moved.tiers[0].items
    invariant(moved.revision === 3 && moved.unranked.length === 0 && sameIdentity(ranked[0], provider)
      && sameIdentity(ranked[1], edited) && ranked[1].title === edited.title && ranked[1].year === edited.year
      && ranked[1].artworkImage === null, 'Metadata editing or Move did not persist.')
    invariant((await second.request(boardPath, 409, 'PUT', initial))?.code === 'revision_conflict', 'Stale writes did not conflict.')
    console.log('Manual Add API saved a private book with its year and cover URL. Fresh login restored the board. Metadata edit, Move and revision conflict passed.')

    phase = 'custom removal and Library independence'
    const remove = draft(moved)
    remove.tiers[0].items = [provider]
    await second.request(boardPath, 200, 'PUT', remove)
    const final = await second.request(boardPath, 200)
    invariant(final.revision === 4 && final.unranked.length === 0 && final.tiers[0].items.length === 1
      && sameIdentity(final.tiers[0].items[0], provider), 'Custom removal did not preserve the ranked provider item.')
    const entries = await second.request('/library', 200)
    invariant(entries.length === 1 && entries[0].userMedia.id === libraryId && sameIdentity(entries[0].media, provider),
      'Tier Lists operations changed the synthetic Library.')
    console.log('Removing the custom card survived reload. The ranked provider item and its Library entry were preserved.')
  } catch {
    console.error('Staging smoke failed during ' + phase + '. Private response details are suppressed.')
    process.exitCode = 1
  } finally {
    const logouts = await Promise.allSettled([second?.logout(), firstLoggedOut ? undefined : first?.logout()])
    if (logouts.some(result => result.status === 'rejected')) {
      console.error('A synthetic session logout could not be verified.')
      process.exitCode = 1
    }
  }
}

if (process.argv[2] === 'prepare') {
  writeFileSync(fixturePath, JSON.stringify({
    email: 'release007-' + randomBytes(16).toString('hex') + '@example.invalid',
    password: randomBytes(32).toString('hex'),
  }), { flag: 'wx', mode: 0o600 })
} else if (process.argv[2] === 'run') {
  await run()
} else {
  process.exitCode = 1
}
