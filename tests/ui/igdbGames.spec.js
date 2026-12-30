import { checkLayout, expect, test } from './fixtures.js'
import { fullApp } from './fullAppFixture.js'

const discoverGames = '/api/v1/discover/game'
const library = '/api/v1/library'
const gameSearch = 'GET ' + discoverGames
const saveGame = 'POST ' + library
const search = page => page.getByLabel('Game title', { exact: true })
const catalogue = page => page.getByLabel('Games catalogue', { exact: true })
const submit = page => page.getByRole('button', { name: 'Search', exact: true }).click()
const results = page => page.locator('.game-card')
const detailLinks = card => card.getByRole('heading').getByRole('link')
const collectionCards = page => page.locator('.collection-card[data-type="game"]')
const ok = data => ({ json: { data } })
const identity = ({ source, mediaType, sourceId }) => ({ source, mediaType, sourceId })
const cover = 'https://images.igdb.com/igdb/image/upload/t_cover_big/coSyntheticPilot.jpg'
const igdbRoute = '/discover?type=game&gameProvider=igdb'

function gamePilot(sandbox, eligible = true) {
  const { state, records } = fullApp(sandbox)
  state.user.igdbPilot = eligible
  const rawg = records.game[0]
  const original = {
    source: 'igdb', mediaType: 'game', sourceId: rawg.sourceId, title: rawg.title,
    releaseDate: '2025-03-12', releaseYear: '2025', platforms: ['PC (Microsoft Windows)'],
    gameType: 'Main Game', coverImage: cover,
  }
  const port = {
    ...original, sourceId: '7400', gameType: 'Port', versionTitle: 'Anniversary Edition',
    parentGameId: original.sourceId, parentGameTitle: 'The Lantern Atlas Original', coverImage: null,
  }
  const igdb = [original, port]
  sandbox.artwork[cover] = '<svg xmlns="http://www.w3.org/2000/svg" width="160" height="240"><rect width="100%" height="100%" fill="#48705d"/><circle cx="80" cy="120" r="44" fill="#e1c47c"/></svg>'
  for (const media of igdb) {
    sandbox.apiResponses['GET /api/v1/media/game/igdb/' + media.sourceId] = ok({
      ...identity(media), title: media.title, ...(media.coverImage ? { artworkImage: media.coverImage } : {}),
      details: {
        releaseDate: media.releaseDate, platforms: media.platforms, gameType: media.gameType,
        versionTitle: media.versionTitle, parentGameId: media.parentGameId, parentGameTitle: media.parentGameTitle,
      },
    })
  }
  const searches = []
  let respond = ({ provider }) => ok(provider === 'igdb' ? igdb : [rawg])
  sandbox.apiResponses[gameSearch] = request => {
    const url = new URL(request.url())
    const params = { provider: url.searchParams.get('provider') || 'rawg', q: url.searchParams.get('q') }
    searches.push(params)
    if (params.provider === 'igdb') expect(state.user.igdbPilot).toBe(true)
    return respond(params, request)
  }
  state.library = state.library.filter(item => item.userMedia.mediaKey === `rawg:game:${rawg.sourceId}`)
  const track = (media, id) => ({ media, userMedia: {
    id, mediaKey: `${media.source}:${media.mediaType}:${media.sourceId}`, status: 'want-to-play', rating: null,
  } })
  const saves = []
  sandbox.apiResponses[saveGame] = request => {
    const body = request.postDataJSON()
    const { source, mediaType, sourceId } = body.media
    saves.push(body)
    expect(request.headers()['x-account-id']).toBe(state.user.id)
    expect(request.headers()['x-csrf-token']).toBe('synthetic-complete-token')
    if (source === 'igdb') expect(state.user.igdbPilot).toBe(true)
    const media = [...records.game, ...igdb].find(game => game.source === source && game.mediaType === mediaType && game.sourceId === sourceId)
    expect(body).toEqual({ media: identity(media) })
    const existing = state.library.find(item => item.userMedia.mediaKey === `${source}:${mediaType}:${sourceId}`)
    if (existing) return ok({ added: false, item: existing })
    const item = track(media, String(900 + saves.length))
    state.library.unshift(item)
    return ok({ added: true, item })
  }
  return { state, rawg, rawgMissing: records.game[5], original, port, searches, saves, track,
    respondWith: reply => { respond = reply } }
}

async function openGameSearch(page, query) {
  await page.goto(igdbRoute)
  await expect(catalogue(page)).toHaveValue('igdb')
  await search(page).fill(query)
  await submit(page)
}

test('switches Game catalogue without searching, keeps stale responses out and uses RAWG in All', async ({ page, sandbox }) => {
  const { rawg, original, port, searches, respondWith } = gamePilot(sandbox)
  const rawgResponse = Promise.withResolvers()
  respondWith(({ provider }, request) => {
    if (provider === 'rawg' && searches.length === 1) {
      sandbox.expectAbort(request)
      return rawgResponse.promise
    }
    return ok(provider === 'igdb' ? [original, port] : [rawg])
  })
  try {
    await page.clock.install()
    await page.goto('/discover?type=game')
    await expect(catalogue(page)).toHaveValue('rawg')
    await search(page).pressSequentially('lantern')
    await page.clock.fastForward(500)
    expect(searches).toEqual([])
    await submit(page)
    await expect.poll(() => searches).toEqual([{ provider: 'rawg', q: 'lantern' }])

    const cancelled = page.waitForEvent('requestfailed', request => new URL(request.url()).pathname === discoverGames)
    await catalogue(page).selectOption('igdb')
    await cancelled
    await expect(search(page)).toHaveValue('lantern')
    await expect(page).toHaveURL(igdbRoute)
    await page.clock.fastForward(500)
    expect(searches).toHaveLength(1)
    await expect(results(page)).toHaveCount(0)
    await submit(page)
    await expect(results(page)).toHaveCount(2)
    await expect(detailLinks(results(page).first())).toHaveAttribute('href', '/media/game/igdb/' + original.sourceId)
    rawgResponse.resolve(ok([{ ...rawg, title: 'Late RAWG result' }]))
    await expect(results(page)).toHaveCount(2)
    await expect(page.getByText('Late RAWG result')).toHaveCount(0)

    await page.getByRole('group', { name: 'Choose a discovery type' }).getByRole('button', { name: 'All', exact: true }).click()
    await expect(catalogue(page)).toHaveCount(0)
    await page.locator('#all-query').fill('all lantern')
    await submit(page)
    const games = page.getByRole('region', { name: 'Games', exact: true })
    await expect(detailLinks(games.locator('article'))).toHaveAttribute('href', '/media/game/rawg/' + rawg.sourceId)
    await expect.poll(() => searches).toEqual([
      { provider: 'rawg', q: 'lantern' }, { provider: 'igdb', q: 'lantern' }, { provider: 'rawg', q: 'all lantern' },
    ])
    await page.goBack()
    await page.goBack()
    await expect(catalogue(page)).toHaveValue('igdb')
    await expect(results(page)).toHaveCount(2)
    expect(searches).toHaveLength(3)
  } finally {
    rawgResponse.resolve(ok([rawg]))
  }
})

test('distinguishes same-name games and saves only exact approved variants', async ({ page, sandbox }) => {
  const { rawg, original, port, saves, state } = gamePilot(sandbox)
  await openGameSearch(page, 'lantern')
  await expect(results(page)).toHaveCount(2)
  const originalCard = results(page).filter({ hasText: 'Main Game' })
  const portCard = results(page).filter({ hasText: 'Anniversary Edition' })
  await expect(originalCard).toContainText('IGDB')
  await expect(originalCard).toContainText('PC (Microsoft Windows)')
  await expect(originalCard).toContainText('2025')
  await expect(portCard).toContainText('The Lantern Atlas Original')
  const openOriginal = '/media/game/igdb/' + original.sourceId
  const openPort = '/media/game/igdb/' + port.sourceId
  await expect(detailLinks(originalCard)).toHaveAttribute('href', openOriginal)
  await expect(detailLinks(portCard)).toHaveAttribute('href', openPort)

  const add = card => card.getByRole('button', { name: /^Add to Library:/ })
  const saved = card => card.getByRole('button', { name: /^In Library:/ })
  const separately = page.getByRole('button', { name: 'Add separately', exact: true })
  await add(portCard).click()
  await expect(separately).toBeVisible()
  expect(saves).toEqual([])
  await expect(page.getByRole('link', { name: /Open existing/ })).toHaveAttribute('href', '/media/game/rawg/' + rawg.sourceId)
  await page.getByRole('button', { name: 'Cancel', exact: true }).click()
  await expect(separately).toHaveCount(0)
  expect(saves).toEqual([])

  await detailLinks(portCard).click()
  await expect(page).toHaveURL(openPort)
  await page.getByRole('button', { name: /^Add to Library:/ }).click()
  await expect(separately).toBeVisible()
  await separately.click()
  await expect.poll(() => saves).toEqual([{ media: identity(port) }])
  await page.getByRole('link', { name: '← Back to Discover' }).click()
  await expect(saved(portCard)).toBeDisabled()
  await expect(add(originalCard)).toBeEnabled()
  await add(originalCard).click()
  await separately.click()
  await expect(saved(originalCard)).toBeDisabled()
  expect(saves).toEqual([{ media: identity(port) }, { media: identity(original) }])
  expect(state.library.map(item => identity(item.media))).toEqual([original, port, rawg].map(identity))
})

test('keeps pilot results and possible matches scoped to the current account', async ({ page, sandbox }) => {
  const { state, rawg, original, searches, saves, respondWith } = gamePilot(sandbox)
  const accountA = state.user.id
  const accountB = '84'
  const lateResponse = Promise.withResolvers()
  respondWith(({ provider, q }, request) => {
    if (provider === 'rawg') return ok([rawg])
    if (state.user.id === accountA && q === 'pending') {
      sandbox.expectAbort(request)
      return lateResponse.promise
    }
    return ok([{ ...original, versionTitle: state.user.id === accountA ? 'First-account version' : 'Current-account version' }])
  })
  try {
    await openGameSearch(page, 'lantern')
    await expect(results(page)).toContainText(rawg.title)
    await search(page).fill('pending')
    await submit(page)
    await expect.poll(() => searches).toHaveLength(2)
    const cancelled = page.waitForEvent('requestfailed', request => new URL(request.url()).searchParams.get('q') === 'pending')
    const header = page.getByRole('banner')
    await header.getByLabel('Account menu').click()
    await header.getByRole('button', { name: 'Logout', exact: true }).click()
    await expect(page).toHaveURL(/\/$/)
    await cancelled
    state.user = { ...state.user, id: accountB, email: 'second@example.test' }
    state.library = []
    if (!await header.getByRole('link', { name: 'Login', exact: true }).isVisible()) {
      await header.getByLabel('Account menu').click()
    }
    await header.getByRole('link', { name: 'Login', exact: true }).click()
    await page.getByLabel('Email', { exact: true }).fill(state.user.email)
    await page.getByLabel('Password', { exact: true }).fill('synthetic-password-only')
    await page.getByRole('button', { name: 'Login', exact: true }).click()
    await expect(page).not.toHaveURL(/\/login/)

    await page.getByRole('link', { name: 'Discover', exact: true }).filter({ visible: true }).click()
    await expect(page).toHaveURL(/\/discover/)
    await page.getByRole('group', { name: 'Choose a discovery type' }).getByRole('button', { name: 'Games', exact: true }).click()
    await catalogue(page).selectOption('igdb')
    await search(page).fill('lantern')
    await submit(page)
    await expect(results(page)).toContainText('Current-account version')
    lateResponse.resolve(ok([{ ...original, title: 'Previous account late result' }]))
    await expect(page.getByText('Previous account late result')).toHaveCount(0)
    await expect(results(page)).toContainText('Current-account version')
    await results(page).getByRole('button', { name: /^Add to Library:/ }).click()
    await expect.poll(() => saves).toEqual([{ media: identity(original) }])
    await expect(page.getByRole('button', { name: 'Add separately', exact: true })).toHaveCount(0)
    expect(searches).toEqual([
      { provider: 'igdb', q: 'lantern' }, { provider: 'igdb', q: 'pending' }, { provider: 'igdb', q: 'lantern' },
    ])
  } finally {
    lateResponse.resolve(ok([]))
  }
})

test('keeps the IGDB gate closed on a direct URL and maintains old RAWG links', async ({ page, sandbox }) => {
  const { rawg, searches, saves } = gamePilot(sandbox, false)
  await page.goto(igdbRoute + '&q=unavailable')
  await expect(search(page)).toBeVisible()
  await expect(catalogue(page)).toHaveCount(0)
  expect(searches.every(({ provider }) => provider === 'rawg')).toBe(true)
  await page.goto('/discover?type=game&q=lantern')
  const href = '/media/game/rawg/' + rawg.sourceId
  await expect(detailLinks(results(page))).toHaveAttribute('href', href)
  await detailLinks(results(page)).click()
  await expect(page).toHaveURL(href)
  expect(searches.every(({ provider }) => provider === 'rawg')).toBe(true)
  expect(saves).toHaveLength(0)
})

test('returns from login to the exact IGDB result without automatically saving it', async ({ page, sandbox }) => {
  const { state, original, searches, saves } = gamePilot(sandbox)
  state.authenticated = false
  const resultId = 'result-igdb.' + original.sourceId
  const target = '/discover?type=game&q=lantern&gameProvider=igdb#' + resultId
  await page.goto('/login?returnTo=' + encodeURIComponent(target))
  await expect(page.getByLabel('Email', { exact: true })).toBeVisible()
  expect(searches).toEqual([])
  await page.getByLabel('Email', { exact: true }).fill(state.user.email)
  await page.getByLabel('Password', { exact: true }).fill('synthetic-password-only')
  await page.getByRole('button', { name: 'Login', exact: true }).click()
  await expect(page).toHaveURL(target)
  const result = page.locator('[id="' + resultId + '"]')
  await expect(result).toBeFocused()
  await expect(detailLinks(result)).toHaveAttribute('href', '/media/game/igdb/' + original.sourceId)
  await expect(result.getByRole('button', { name: /^Add to Library:/ })).toBeEnabled()
  expect(searches).toEqual([{ provider: 'igdb', q: 'lantern' }])
  expect(saves).toEqual([])
})

test('uses 2:3 portraits for landscape, portrait and missing game artwork in mixed Libraries', async ({ page, sandbox }) => {
  const { state, rawg, rawgMissing, original, port, track } = gamePilot(sandbox)
  state.library = [track(rawg, '900'), track(original, '901'), track(rawgMissing, '902'), track(port, '903')]
  await page.goto('/library')
  await page.getByRole('group', { name: 'Library media type' }).getByRole('button', { name: 'Games', exact: true }).click()
  const cards = collectionCards(page)
  await expect(cards).toHaveCount(4)
  for (const card of await cards.all()) await expect(card.locator('.media-artwork')).toHaveCSS('aspect-ratio', '2 / 3')
  const rawgCard = cards.filter({ has: page.locator('h3 a[href="/media/game/rawg/' + rawg.sourceId + '"]') })
  const igdbCard = cards.filter({ has: page.locator('h3 a[href="/media/game/igdb/' + original.sourceId + '"]') })
  for (const [card, width, height] of [[rawgCard, 800, 480], [igdbCard, 160, 240]]) {
    await card.scrollIntoViewIfNeeded()
    const artwork = card.locator('.media-artwork img')
    await expect(artwork).toHaveJSProperty('naturalWidth', width)
    await expect(artwork).toHaveJSProperty('naturalHeight', height)
    await expect(artwork).toHaveCSS('object-fit', 'contain')
  }
  await expect(cards.getByText('No artwork', { exact: true })).toHaveCount(2)
  await expect(page.getByRole('link', { name: 'RAWG', exact: true })).toBeVisible()
  await expect(page.getByRole('link', { name: 'IGDB', exact: true })).toBeVisible()
  await checkLayout(page)
})
