import { readFile, writeFile } from 'node:fs/promises'
import { test, expect, capture, checkLayout } from './fixtures.js'
import { fullApp, pilotCatalogue } from './fullAppFixture.js'

const enabled = process.env.MYFUNLIST_UI_TEST_TIER_LISTS === 'true'
const root = '/api/v1/tier-lists'
const boardId = '9007199254740993'
const secondId = '42'
const date = '2026-11-22T10:30:00.000000Z'
const ok = data => ({ json: { data } })
const failure = (status, code, headers = {}) => ({ status, headers, json: { error: { code, message: 'Synthetic fixture error.' } } })
const button = (page, name) => page.getByRole('button', { name, exact: true })
const picker = page => page.locator('.tier-editor-controls').getByRole('button', { name: 'Add media' }).click()
const lane = (page, name) => page.getByRole('region', { name, exact: true })
const dialog = page => page.getByRole('dialog')
const logoutCall = 'POST /api/v1/auth/logout'
const boardRead = `GET ${root}/${boardId}`
const shareRead = `GET /api/v1/list-sharing/tier-lists/${boardId}`
const heading = (page, name) => page.getByRole('heading', { name, exact: true })
const continueDraft = page => page.getByRole('link', { name: 'Continue unsaved draft' })

async function editTitle(page, title) {
  await button(page, 'Edit details').click()
  await page.getByLabel('Title', { exact: true }).fill(title)
}

async function loginToTierLists(page, email) {
  await page.locator('.guest-auth-actions').getByRole('link', { name: 'Login' }).click()
  await expect(page).toHaveURL('/login?returnTo=/tier-lists')
  await page.getByLabel('Email', { exact: true }).fill(email)
  await page.getByLabel('Password', { exact: true }).fill('synthetic-password')
  await button(page, 'Login').click()
  await expect(page).toHaveURL('/tier-lists')
}

async function overviewFromHome(page) {
  await page.getByRole('link', { name: 'Lists', exact: true }).filter({ visible: true }).first().click()
  await page.getByRole('link', { name: 'Tier Lists', exact: true }).click()
}

async function expectHiddenDraft(page, title) {
  await expect(page.getByText('Your session ended. Please log in again.')).toBeVisible()
  await expect(page.getByText('Log in to the same account to recover your unsaved draft in this tab.')).toBeVisible()
  await expect(page.getByText(title, { exact: true })).toHaveCount(0)
  await expect(page.locator('.tier-board, .tier-dialog, #tier-board-details')).toHaveCount(0)
}

const toCard = media => ({
  source: media.source, mediaType: media.mediaType, sourceId: media.sourceId,
  title: media.title, artworkImage: media.artworkImage ?? media.posterImage ?? media.coverImage ?? null,
})
const identity = ({ source, mediaType, sourceId }) => ({ source, mediaType, sourceId })
const theme = async (page, value) => {
  if (await page.locator('html').getAttribute('data-theme') !== value) {
    const target = page.getByRole('button', { name: 'Switch to ' + value + ' mode' }).filter({ visible: true })
    await target.click()
  }
  await expect(page.locator('html')).toHaveAttribute('data-theme', value)
}

function mockBoards(sandbox) {
  const app = fullApp(sandbox)
  delete sandbox.apiResponses['POST /api/v1/library']
  const { records } = app
  const catalogue = Object.values(records).flat().map(toCard)
  const createBoard = (id, title, allowedTypes = ['movie', 'tv', 'book', 'game'], description = null) => ({
    id, title, description, allowedTypes, revision: 1, createdAt: date, updatedAt: date,
    tiers: ['S', 'A', 'B', 'C', 'D'].map((name, i) => ({ key: name.toLowerCase(), name,
      color: ['Lime', 'Amber', 'Coral', 'Teal', 'Violet'][i], items: [] })), unranked: [],
  })
  const saved = createBoard(boardId, 'After Hours', undefined, 'Stories from a fictional catalogue.')
  saved.tiers[0].items = [records.book[4], records.game[1], records.movie[1]].map(toCard)
  saved.tiers[2].items = [toCard(records.tv[5])]
  saved.unranked = [toCard(records.book[1])]
  const state = { ...app, catalogue, boards: new Map([[boardId, saved], [secondId, createBoard(secondId, 'Weekend picks')]]),
    create: [], prepare: [], saves: [], deletes: [], onSave: null, onPrepare: null, onCreate: null, missing: new Set(), cursors: [] }
  const summary = ({ tiers, unranked, ...base }) => ({ ...base, itemCount: unranked.length + tiers.reduce((n, t) => n + t.items.length, 0) })
  function register(id) {
    const path = root + '/' + id
    sandbox.apiResponses['GET ' + path] = () => state.missing.has(id) ? failure(404, 'tier_list_not_found') : ok(state.boards.get(id))
    sandbox.apiResponses['POST ' + path + '/media/prepare'] = request => {
      const body = request.postDataJSON()
      expect(Object.keys(body).sort()).toEqual(['mediaType', 'source', 'sourceId'])
      expect(request.headers()['x-csrf-token']).toBe('synthetic-complete-token')
      state.prepare.push(body)
      if (state.onPrepare) return state.onPrepare(body)
      return ok(state.catalogue.find(media => JSON.stringify(identity(media)) === JSON.stringify(body)))
    }
    sandbox.apiResponses['PUT ' + path] = request => {
      const body = request.postDataJSON()
      for (const item of [...body.unranked, ...body.tiers.flatMap(tier => tier.items)]) {
        expect(Object.keys(item).sort()).toEqual(item.source === 'custom'
          ? ['artworkImage', 'mediaType', 'source', 'sourceId', 'title', 'year'] : ['mediaType', 'source', 'sourceId'])
      }
      for (const item of body.removedItems || []) {
        expect(Object.keys(item).sort()).toEqual(['mediaType', 'source', 'sourceId'])
      }
      expect(request.headers()['x-account-id']).toBe(app.state.user.id)
      state.saves.push(body)
      if (state.saveRejection) {
        const rejected = state.saveRejection(request)
        if (rejected) return rejected
      } else expect(request.headers()['x-csrf-token']).toBe('synthetic-complete-token')
      const previous = state.boards.get(id)
      const resolve = item => item.source === 'custom' ? item
        : state.catalogue.find(media => JSON.stringify(identity(media)) === JSON.stringify(item))
      const next = { ...previous, title: body.title, description: body.description, revision: previous.revision + 1,
        allowedTypes: body.allowedTypes, tiers: body.tiers.map(tier => ({ ...tier, items: tier.items.map(resolve) })),
        unranked: body.unranked.map(resolve) }
      return state.onSave ? state.onSave(previous, next, body) : (state.boards.set(id, next), ok(next))
    }
    sandbox.apiResponses['DELETE ' + path] = request => {
      state.deletes.push(request.postDataJSON())
      state.boards.delete(id)
      return { status: 204, body: '' }
    }
  }
  register(boardId)
  register(secondId)
  sandbox.apiResponses['GET ' + root] = request => {
    const cursor = new URL(request.url()).searchParams.get('beforeId')
    state.cursors.push(cursor)
    if (cursor) return ok({ boards: [summary(state.boards.get(secondId))], nextCursor: null })
    const first = state.boards.get(boardId)
    return ok({ boards: first ? [summary(first)] : [], nextCursor: first ? boardId : null })
  }
  sandbox.apiResponses['POST ' + root] = request => {
    const body = request.postDataJSON()
    const key = request.headers()['idempotency-key']
    expect(request.headers()['x-csrf-token']).toBe('synthetic-complete-token')
    state.create.push({ body, key })
    const id = '43'
    if (!state.boards.has(id)) {
      state.boards.set(id, createBoard(id, body.title, body.allowedTypes, body.description))
      register(id)
    }
    return state.onCreate?.() ?? ok(state.boards.get(id))
  }
  return state
}

test('normal shell leaves Tier Lists navigation and requests disabled', async ({ page, sandbox }) => {
  test.skip(enabled, 'This test uses the ordinary disabled test server.')
  await page.goto('/')
  await expect(page.getByRole('link', { name: 'MyFunList home', exact: true }).filter({ visible: true })).toBeVisible()
  await expect(page.getByRole('link', { name: 'Tier Lists' })).toHaveCount(0)
  await page.goto('/tier-lists')
  await expect(page).toHaveURL('/lists')
  await expect(page.locator('.tier-integration')).toHaveCount(0)
  expect(sandbox.apiCalls.filter(call => call.includes(root))).toEqual([])
})

test.describe('isolated Tier Lists integration', () => {
  test.skip(!enabled, 'Opt in to the browser-only Tier Lists integration flag.')

  test('mixed IGDB board keeps portrait artwork, independent credits and no automatic upload', async ({ page, sandbox }) => {
    const state = mockBoards(sandbox)
    const board = state.boards.get(boardId)
    board.coverId = null
    const artworkImage = 'https://images.igdb.com/igdb/image/upload/t_cover_big/coFixture.jpg'
    sandbox.artwork[artworkImage] = '<svg xmlns="http://www.w3.org/2000/svg" width="100" height="135"></svg>'
    board.tiers[0].items.unshift({ ...toCard(state.records.game[1]), source: 'igdb', artworkImage, gameType: 'Port' })
    await page.goto('/tier-lists/' + boardId)
    const port = page.locator('.tier-media-card').filter({ hasText: 'Port' })
    await expect(port.locator('.media-artwork')).toHaveCSS('aspect-ratio', '2 / 3')
    await expect(port.locator('img')).toHaveCSS('object-fit', 'contain')
    await expect(port.locator('img')).toHaveJSProperty('naturalWidth', 100)
    await expect(port.locator('.media-artwork__backdrop')).toHaveCount(0)
    for (const source of ['igdb', 'rawg', 'tmdb']) await expect(page.locator('.' + source + '-attribution')).toBeVisible()
    await checkLayout(page)
    expect(sandbox.apiCalls).not.toContain('PUT ' + root + '/' + boardId + '/cover')
  })

  test('places saved IGDB items through My Library and keeps Tier List Discover on RAWG', async ({ page, sandbox }) => {
    const state = mockBoards(sandbox)
    const libraryMedia = {
      ...state.records.game[0], source: 'igdb', title: 'The Synthetic Port',
      artworkImage: null, coverImage: null, posterImage: null, gameType: 'Port',
    }
    state.state.user.igdbPilot = true
    state.state.library.push({ media: libraryMedia, userMedia: {
      id: '925', mediaKey: `igdb:game:${libraryMedia.sourceId}`, status: 'want-to-play', rating: null,
    } })
    state.catalogue.push({ ...toCard(libraryMedia), gameType: 'Port' })
    const gameSearches = []
    sandbox.apiResponses['GET /api/v1/discover/game'] = request => {
      gameSearches.push(new URL(request.url()).searchParams.get('provider'))
      return ok([state.records.game[0]])
    }
    await page.goto('/tier-lists/' + boardId)
    await picker(page)
    await page.getByLabel('Search your Library').fill(libraryMedia.title)
    await button(page, 'Add The Synthetic Port').click()
    await expect(button(page, 'The Synthetic Port is in this Tier List')).toBeDisabled()
    expect(state.prepare).toEqual([])

    await page.getByRole('tab', { name: 'Discover' }).click()
    await page.getByLabel('Media category').selectOption('game')
    await page.getByLabel('Search Discover').fill('Lantern')
    await button(page, 'Search').click()
    await expect(button(page, 'Add The Lantern Atlas to Unranked')).toBeVisible()
    expect(gameSearches).toEqual([null])
    await button(page, 'Done').click()
    await button(page, 'Save').click()
    await expect(page.locator('.tier-save-row')).toContainText('All changes saved')
    expect(state.saves[0].unranked).toContainEqual(identity(libraryMedia))
    expect(state.prepare).toEqual([])
    expect(sandbox.apiCalls).not.toContain('PUT ' + root + '/' + boardId + '/cover')

    state.state.user.igdbPilot = false
    await page.reload()
    await expect(lane(page, 'Unranked')).toContainText(libraryMedia.title)
    await lane(page, 'Unranked').getByRole('button', { name: 'Move or remove The Synthetic Port' }).click()
    await page.getByLabel('Destination tier').selectOption('a')
    await button(page, 'Move item').click()
    await button(page, 'Save').click()
    await expect(page.locator('.tier-save-row')).toContainText('All changes saved')
    expect(state.saves[1].tiers[1].items).toContainEqual(identity(libraryMedia))

    await page.goto('/tier-lists/' + secondId)
    await picker(page)
    await page.getByLabel('Search your Library').fill(libraryMedia.title)
    await expect(button(page, 'Add The Synthetic Port')).toHaveCount(0)
    expect(sandbox.apiCalls).not.toContain('POST /api/v1/library')
  })

  test('generates covers from confirmed saves, retries separately, and uses the cover on all preview cards', async ({ page, context, sandbox }, info) => {
    const state = mockBoards(sandbox)
    const board = state.boards.get(boardId)
    const providerUrl = 'https://image.tmdb.org/t/p/w342/synthetic.jpg'
    const customUrl = 'https://ui-fixtures.invalid/cover-custom.svg'
    const blockedUrl = 'https://ui-fixtures.invalid/cover-unavailable.svg'
    const solid = color => ({
      headers: { 'Access-Control-Allow-Origin': '*' }, contentType: 'image/svg+xml',
      body: `<svg xmlns="http://www.w3.org/2000/svg" width="80" height="120"><rect width="80" height="120" fill="${color}"/></svg>`,
    })
    sandbox.artwork[providerUrl] = solid('#10d556')
    sandbox.artwork[providerUrl.replace('w342', 'w185')] = solid('#10d556')
    sandbox.artwork[customUrl] = solid('#f00688')
    sandbox.artwork[blockedUrl] = { ...solid('#083c67'), contentType: 'text/plain', body: 'Unavailable' }
    const provider = { source: 'tmdb', mediaType: 'movie', sourceId: '44', title: 'Synthetic Film', artworkImage: providerUrl }
    const custom = { source: 'custom', mediaType: 'book', sourceId: '57e31a84-5088-4fb4-b87d-20d811ddc45d',
      title: 'Manual Novel', year: 2024, artworkImage: customUrl }
    const failed = { ...provider, title: 'Failed Film', sourceId: '45', artworkImage: blockedUrl }
    const missing = { ...provider, title: 'Missing Film', sourceId: '46', artworkImage: null }
    board.tiers.forEach(tier => { tier.items = [] })
    Object.assign(board.tiers[0], { name: 'Favourites', color: 'Teal', items: [provider, custom, failed, missing] })
    Object.assign(board, { coverId: null, coverSources: [], unranked: [] })
    state.catalogue.push(provider, failed, missing)
    state.onSave = (_, next) => {
      state.boards.set(boardId, { ...next, coverId: null })
      return ok(state.boards.get(boardId))
    }

    const uploads = []
    const path = root + '/' + boardId
    const coverId = revision => revision.toString().repeat(32)
    sandbox.apiResponses['PUT ' + path + '/cover'] = request => {
      const { 'x-tier-list-revision': rawRevision, 'content-type': type, 'x-csrf-token': token } = request.headers()
      expect(type).toBe('image/png')
      expect(token).toBe('synthetic-complete-token')
      const revision = Number(rawRevision)
      const current = state.boards.get(boardId)
      const png = request.postDataBuffer()
      expect(png.subarray(0, 8).toString('hex')).toBe('89504e470d0a1a0a')
      expect([png.readUInt32BE(16), png.readUInt32BE(20)]).toEqual([960, 540])
      expect(revision).toBe(current.revision)
      uploads.push({ revision, png })
      if (uploads.length === 1) return failure(503, 'service_unavailable')
      current.coverId = coverId(revision)
      current.coverSources = ['tmdb']
      sandbox.apiResponses['GET ' + path + '/cover/' + current.coverId] = request => {
        expect(request.headers()['x-account-id']).toBe(state.state.user.id)
        return { contentType: 'image/png', body: png }
      }
      return ok({ coverId: current.coverId })
    }

    await context.addCookies([{ name: 'synthetic-cover-cookie', value: 'ignored', url: 'http://127.0.0.1:4179' }])
    await page.addInitScript(() => {
      const encode = HTMLCanvasElement.prototype.toBlob
      let failed = false
      HTMLCanvasElement.prototype.toBlob = function (callback, ...args) {
        if (!failed && this.width === 960 && this.height === 540) {
          failed = true
          return callback(null)
        }
        return encode.call(this, callback, ...args)
      }
    })
    await page.goto('/tier-lists')
    const card = page.getByRole('link', { name: 'Open After Hours' })
    await expect(card).toContainText('4 items')
    expect(uploads).toHaveLength(0)
    await card.locator('.tier-board-art').click()
    await expect(button(page, 'Retry cover')).toBeVisible()
    expect(uploads).toHaveLength(0)
    await button(page, 'Retry cover').click()
    await expect.poll(() => uploads.length).toBe(1)
    await expect(button(page, 'Retry cover')).toBeVisible()
    await lane(page, 'Favourites').getByRole('button', { name: 'Move or remove Synthetic Film' }).click()
    await page.getByLabel('Destination tier').selectOption('a')
    await button(page, 'Move item').click()
    await expect(page.locator('.tier-save-row')).toContainText('Unsaved changes')
    expect(uploads.map(upload => upload.revision)).toEqual([1])
    await theme(page, 'dark')
    await button(page, 'Retry cover').click()
    await expect.poll(() => uploads.length).toBe(2)
    expect(uploads[1].png.equals(uploads[0].png)).toBe(true)
    await button(page, 'Save').click()
    await expect(page.locator('.tier-save-row')).toContainText('All changes saved')
    await expect.poll(() => uploads.map(upload => upload.revision)).toEqual([1, 1, 2])
    expect(uploads[2].png.equals(uploads[0].png)).toBe(false)
    const pixels = await page.evaluate(async data => {
      const image = new Image()
      image.src = 'data:image/png;base64,' + data
      await image.decode()
      const canvas = document.createElement('canvas')
      canvas.width = image.width
      canvas.height = image.height
      const context = canvas.getContext('2d')
      context.drawImage(image, 0, 0)
      return [[35, 40], [226, 68], [286, 68], [350, 78], [411, 78]].map(([x, y]) =>
        [...context.getImageData(x, y, 1, 1).data].slice(0, 3))
    }, uploads[0].png.toString('base64'))
    expect(pixels).toEqual([[129, 201, 185], [16, 213, 86], [240, 6, 136], [53, 62, 75], [53, 62, 75]])
    await writeFile(info.outputPath('compact-saved-cover.png'), uploads[2].png)

    await page.getByRole('link', { name: /Back to Tier Lists/ }).click()
    await expect(card.locator('.tier-list-cover')).toHaveJSProperty('naturalWidth', 960)
    await checkLayout(page)
    await capture(page, info, 'owner-cover-dark', card)
    await theme(page, 'light')
    await page.reload()
    await expect(card.locator('.tier-list-cover')).toHaveJSProperty('naturalWidth', 960)
    await checkLayout(page)
    await capture(page, info, 'owner-cover-light', card)
    expect(uploads).toHaveLength(3)

    const owner = { username: 'synthetic_reader', displayName: 'Synthetic Reader' }
    const shareToken = 'a'.repeat(64)
    const cover = { ...owner, title: 'Cover verification board', description: 'A preview of the saved rankings.',
      owner, shareToken, itemCount: 4, tierColors: [], artwork: [], coverId: coverId(2), coverSources: ['tmdb'] }
    const collage = { ...cover, title: 'Custom List collage', shareToken: 'b'.repeat(64), artwork: [custom] }
    sandbox.apiResponses['GET /api/v1/community'] = request => ok({
      items: [new URL(request.url()).searchParams.get('kind') === 'tier-lists' ? cover : collage],
      nextPage: null, tierListsEnabled: true,
    })
    sandbox.apiResponses['GET /api/v1/public-profiles/synthetic_reader'] = request => ok({
      profile: { ...owner, biography: null, avatarUrl: null },
      counts: { lists: 1, 'tier-lists': 1 },
      items: [new URL(request.url()).searchParams.get('kind') === 'tier-lists' ? cover : collage],
      nextCursor: null, tierListsEnabled: true,
    })
    sandbox.apiResponses['GET /api/v1/shared/tier-lists/cover/' + cover.coverId] = async request => {
      const headers = await request.allHeaders()
      expect(headers['x-list-share-token']).toBe(shareToken)
      expect(headers['x-account-id']).toBeUndefined()
      expect(headers.cookie).toBeUndefined()
      return { contentType: 'image/png', body: uploads[2].png }
    }
    sandbox.apiResponses['GET /api/v1/shared/tier-lists'] = request => {
      expect(request.headers()['x-list-share-token']).toBe(shareToken)
      const { tiers, unranked } = state.boards.get(boardId)
      return ok({ ...cover, tiers, unranked, visibility: 'public' })
    }

    await page.goto('/community')
    await expect(page.getByRole('link', { name: /Custom List collage/ }).locator('.media-artwork')).toHaveCount(1)
    await expect(page.locator('.tier-list-cover')).toHaveCount(0)
    await page.getByRole('tab', { name: 'Tier Lists' }).click()
    const sharedCard = page.getByRole('link', { name: /Cover verification board/ })
    await expect(sharedCard.locator('.tier-list-cover')).toHaveJSProperty('naturalWidth', 960)
    await expect(page.getByRole('link', { name: 'Synthetic Reader' })).toBeVisible()
    await checkLayout(page)
    await capture(page, info, 'community-cover-light', sharedCard)
    await page.getByRole('link', { name: 'Synthetic Reader' }).click()
    await expect(page.getByRole('heading', { name: 'Synthetic Reader', exact: true })).toBeVisible()
    await theme(page, 'dark')
    await page.getByRole('tab', { name: 'Tier Lists' }).click()
    await expect(sharedCard.locator('.tier-list-cover')).toHaveJSProperty('naturalWidth', 960)
    await checkLayout(page)
    await capture(page, info, 'profile-cover-dark', sharedCard)
    await sharedCard.locator('.tier-list-cover').click()
    await expect(page).toHaveURL('/shared/tier-lists#' + shareToken)
    await expect(lane(page, 'A')).toContainText('Synthetic Film')
    expect(uploads).toHaveLength(3)
  })

  test('an encoded cover is discarded when the account changes before upload', async ({ page, sandbox }) => {
    const state = mockBoards(sandbox)
    const board = state.boards.get(boardId)
    board.coverId = null
    board.tiers.forEach(tier => { tier.items = [] })
    board.unranked = []
    await page.addInitScript(() => {
      const encode = HTMLCanvasElement.prototype.toBlob
      HTMLCanvasElement.prototype.toBlob = function (callback, ...args) {
        if (this.width === 960 && this.height === 540) {
          window.releaseCover = () => new Promise(resolve => encode.call(this, png => {
            callback(png)
            resolve()
          }, ...args))
        } else encode.call(this, callback, ...args)
      }
    })
    await page.goto('/tier-lists/' + boardId)
    await expect.poll(() => page.evaluate(() => typeof window.releaseCover)).toBe('function')
    state.missing.add(boardId)
    await page.evaluate(async () => {
      const { currentUser } = await import('/src/composables/authState.js')
      currentUser.value = { ...currentUser.value, id: '98' }
    })
    await expect(page.getByText('This tier list is unavailable or was deleted.', { exact: true })).toBeVisible()
    await page.evaluate(() => window.releaseCover())
    expect(sandbox.apiCalls).not.toContain('PUT ' + root + '/' + boardId + '/cover')
  })

  test('renders compact empty and 100-item rankings with bounded overflow', async ({ page }) => {
    await page.goto('/')
    const result = await page.evaluate(async () => {
      const { renderTierListCover } = await import('/src/services/tierListPng.js')
      const original = CanvasRenderingContext2D.prototype.fillText
      let drawn = []
      CanvasRenderingContext2D.prototype.fillText = function (text, ...args) {
        drawn.push(text)
        return original.call(this, text, ...args)
      }
      const tiers = Array.from({ length: 12 }, (_, index) => ({ id: 'rank-' + index, name: 'Rank ' + index, color: 'Coral', items: [] }))
      const empty = await renderTierListCover({ tiers: [tiers[0]], unranked: [] }, new AbortController().signal)
      const emptyLabels = drawn
      drawn = []
      const movies = Array.from({ length: 100 }, (_, index) => ({ title: 'Title ' + index, artworkImage: null }))
      tiers[0].items = movies.slice(0, 60)
      tiers[10].items = movies.slice(60, 90)
      const large = await renderTierListCover({ tiers, unranked: movies.slice(90) }, new AbortController().signal)
      const sizes = await Promise.all([empty, large].map(async png => {
        const view = new DataView(await png.arrayBuffer())
        return [view.getUint32(16), view.getUint32(20)]
      }))
      return { sizes, emptyLabels, labels: drawn.filter(text => text !== 'TI'), tiles: drawn.filter(text => text === 'TI').length }
    })
    expect(result).toEqual({ sizes: [[960, 540], [960, 540]], emptyLabels: ['Rank 0'],
      labels: ['Rank 0', '+50', 'Rank 1', 'Rank 2', 'Rank 3', 'Rank 4', 'Rank 10', '+20', '+6 more tiers · 10 unranked'], tiles: 20 })
  })

  test('simplifies oversized covers once while retaining a valid PNG and crisp tier labels', async ({ page, sandbox }, info) => {
    await page.goto('/')
    const tiles = await page.evaluate(() => {
      const canvas = document.createElement('canvas')
      canvas.width = 54
      canvas.height = 78
      const context = canvas.getContext('2d', { alpha: false })
      const image = context.createImageData(canvas.width, canvas.height)
      let state = 0x65fe21
      return Array.from({ length: 50 }, () => {
        for (let offset = 0; offset < image.data.length; offset += 4) {
          state ^= state << 13
          state ^= state >>> 17
          state ^= state << 5
          image.data.set([state & 255, (state >>> 8) & 255, (state >>> 16) & 255, 255], offset)
        }
        context.putImageData(image, 0, 0)
        return canvas.toDataURL('image/png').split(',')[1]
      })
    })
    const urls = tiles.map((tile, index) => {
      const url = `https://ui-fixtures.invalid/tier-dense-cover-${index}.png`
      sandbox.artwork[url] = { contentType: 'image/png', headers: { 'Access-Control-Allow-Origin': '*' },
        body: Buffer.from(tile, 'base64') }
      return url
    })
    const limit = 1024 * 1024
    const result = await page.evaluate(async ({ urls, limit }) => {
      const { renderTierListCover } = await import('/src/services/tierListPng.js')
      const tiers = ['Lime', 'Amber', 'Coral', 'Teal', 'Violet'].map((color, lane) => ({
        id: 'rank-' + lane, name: 'Favourites ' + lane, color,
        items: urls.slice(lane * 10, lane * 10 + 10).map((artworkImage, index) => ({ title: 'Title ' + index, artworkImage })),
      }))
      const board = { tiers, unranked: [] }
      let encodes = []
      let forceOversize = 1
      const encode = HTMLCanvasElement.prototype.toBlob
      HTMLCanvasElement.prototype.toBlob = function (callback, ...args) {
        encode.call(this, png => {
          encodes.push(png)
          // De compacte lay-out beperkt ook bij ruis de eerste PNG. Simuleer een grotere encoderuitvoer.
          const padding = forceOversize-- > 0 ? Math.max(0, limit + 1 - png.size) : 0
          callback(padding ? new Blob([png, new Uint8Array(padding)], { type: 'image/png' }) : png)
        }, ...args)
      }
      async function rail(png) {
        const bitmap = await createImageBitmap(png)
        const canvas = document.createElement('canvas')
        canvas.width = bitmap.width
        canvas.height = bitmap.height
        const context = canvas.getContext('2d')
        context.drawImage(bitmap, 0, 0)
        bitmap.close()
        return context.getImageData(0, 0, 188, canvas.height).data
      }
      try {
        const optimized = await renderTierListCover(board, new AbortController().signal)
        const [originalRail, optimizedRail] = await Promise.all([rail(encodes[0]), rail(optimized)])
        const header = new DataView(await optimized.arrayBuffer())
        const success = {
          firstBytes: encodes[0].size, optimizedBytes: optimized.size, attempts: encodes.length,
          width: header.getUint32(16), height: header.getUint32(20),
          bitDepth: header.getUint8(24), colorType: header.getUint8(25), interlace: header.getUint8(28),
          sameLabels: originalRail.every((byte, index) => byte === optimizedRail[index]),
        }
        encodes = []
        forceOversize = 2
        const failure = await renderTierListCover(board, new AbortController().signal).catch(error => error.message)
        return { ...success, failure, failedAttempts: encodes.length }
      } finally {
        HTMLCanvasElement.prototype.toBlob = encode
      }
    }, { urls, limit })
    await writeFile(info.outputPath('dense-cover-sizes.json'), JSON.stringify(result))
    expect(result.firstBytes).toBeGreaterThan(limit / 2)
    expect(result.optimizedBytes).toBeLessThan(result.firstBytes * 0.6)
    expect(result).toMatchObject({ attempts: 2, width: 960, height: 540, bitDepth: 8, interlace: 0, sameLabels: true,
      failure: 'Could not encode a cover within the size limit.', failedAttempts: 2 })
    expect([2, 6]).toContain(result.colorType)
  })

  test.describe('PNG export', () => {
    test.use({ acceptDownloads: true })

    test('downloads the whole mixed draft with theme colors and cover fallbacks', async ({ page, sandbox }, info) => {
      const state = mockBoards(sandbox)
      const board = state.boards.get(boardId)
      const providerCover = 'https://ui-fixtures.invalid/png-provider.svg'
      const customCover = 'https://ui-fixtures.invalid/png-custom.svg'
      const unavailableCover = 'https://ui-fixtures.invalid/png-unavailable.png'
      const igdbCover = 'https://images.igdb.com/igdb/image/upload/t_cover_big/coPrivatePng.jpg'
      const solidCover = color => ({
        headers: { 'access-control-allow-origin': '*' }, contentType: 'image/svg+xml',
        body: `<svg xmlns="http://www.w3.org/2000/svg" width="80" height="120"><rect width="80" height="120" fill="${color}"/></svg>`,
      })
      sandbox.artwork[providerCover] = solidCover('#10d556')
      sandbox.artwork[customCover] = solidCover('#f00688')
      sandbox.artwork[igdbCover] = solidCover('#ac6014')
      sandbox.artwork[unavailableCover] = {
        headers: { 'access-control-allow-origin': '*' }, contentType: 'text/plain', body: 'Synthetic unavailable art',
      }
      const movie = (sourceId, title, artworkImage = null) => ({ source: 'tmdb', mediaType: 'movie', sourceId, title, artworkImage })
      const custom = {
        source: 'custom', mediaType: 'book', sourceId: '57e31a84-5088-4fb4-b87d-20d811ddc45d',
        title: 'The Glass Orchard', year: 2024, artworkImage: customCover,
      }
      board.tiers[0].items = [movie('42', 'An Evening at the Cinema', providerCover), custom,
        ...Array.from({ length: 95 }, (_, index) => movie(String(1000 + index), 'Fictional film ' + (index + 1)))]
      board.tiers[2].name = 'Films to revisit'
      board.tiers[2].items = [movie('43', 'Unavailable art', unavailableCover)]
      board.unranked = [movie('44', 'A very long unranked title with its final words Beyond the Horizon'), {
        source: 'igdb', mediaType: 'game', sourceId: '44', title: 'Private IGDB Game',
        year: 2044, gameType: 'Private Variant', artworkImage: igdbCover,
      }]

      await page.addInitScript(() => {
        const original = CanvasRenderingContext2D.prototype.fillText
        window.exportedText = []
        window.exportedImages = []
        CanvasRenderingContext2D.prototype.fillText = function (text, x, y, ...args) {
          window.exportedText.push({ text, y: y * this.getTransform().d })
          return original.call(this, text, x, y, ...args)
        }
        window.Image = class extends window.Image {
          set src(url) {
            window.exportedImages.push(url)
            super.src = url
          }
          get src() { return super.src }
        }
      })
      await page.goto('/tier-lists/' + boardId)
      await expect(page.getByRole('heading', { name: 'After Hours' })).toBeVisible()
      const selectedTheme = info.project.name === 'mobile' ? 'dark' : 'light'
      await theme(page, selectedTheme)
      await button(page, 'Edit details').click()
      await page.getByLabel('Title', { exact: true }).fill('Cinema / 春')
      await button(page, 'Edit details').click()
      await expect(page.locator('.tier-save-row')).toContainText('Unsaved changes')

      const downloadEvent = page.waitForEvent('download')
      await button(page, 'Download PNG').click()
      const download = await downloadEvent
      expect(download.suggestedFilename()).toBe('tier-list-Cinema-春.png')
      const pngPath = info.outputPath(selectedTheme + '-tier-list.png')
      await download.saveAs(pngPath)
      const bytes = await readFile(pngPath)
      expect(bytes.subarray(0, 8).toString('hex')).toBe('89504e470d0a1a0a')
      const image = await page.evaluate(async data => {
        const png = new Image()
        png.src = 'data:image/png;base64,' + data
        await png.decode()
        const canvas = document.createElement('canvas')
        canvas.width = png.width
        canvas.height = png.height
        const context = canvas.getContext('2d')
        context.drawImage(png, 0, 0)
        const pixels = context.getImageData(0, 0, png.width, png.height).data
        const targetCoverColors = [[16, 213, 86], [240, 6, 136]]
        const coverColors = targetCoverColors.map(([r, g, b]) => {
          for (let offset = 4; offset < pixels.length; offset += 4) {
            if (pixels[offset] === r && pixels[offset + 1] === g && pixels[offset + 2] === b) return true
          }
          return false
        })
        return { width: png.width, height: png.height, background: [...pixels.slice(0, 3)], coverColors,
          text: window.exportedText }
      }, bytes.toString('base64'))
      expect(image.width).toBeGreaterThan(1000)
      expect(image.height).toBeGreaterThan(page.viewportSize().height * 2)
      expect(image.background).toEqual(selectedTheme === 'dark' ? [16, 19, 16] : [247, 248, 242])
      expect(image.coverColors).toEqual([true, true])
      const labels = image.text.map(entry => entry.text).join(' ')
      for (const label of ['Cinema / 春', 'The Glass Orchard', 'Custom', '2024', 'Fictional film 95',
        'Films to revisit', 'Unavailable art', 'Unranked', 'Beyond the Horizon', 'No cover', 'Game']) {
        expect(labels).toContain(label)
      }
      for (const redacted of ['Private IGDB', 'Private Variant', '2044']) expect(labels).not.toContain(redacted)
      const requestedImages = await page.evaluate(() => window.exportedImages)
      expect(requestedImages).toContain(providerCover)
      expect(requestedImages).not.toContain(igdbCover)
      expect(image.text.filter(entry => entry.text.startsWith('Fictional film'))).toHaveLength(95)
      expect(Math.max(...image.text.map(entry => entry.y))).toBeLessThan(image.height)
      expect(state.saves).toEqual([])
      await expect(page.locator('.tier-save-row')).toContainText('Unsaved changes')
      await expect(button(page, 'Download PNG')).toBeEnabled()
    })

    test('leaving a board cancels its pending download', async ({ page, sandbox }) => {
      const state = mockBoards(sandbox)
      const board = state.boards.get(boardId)
      board.unranked = []
      for (const rank of board.tiers) rank.items = []
      await page.addInitScript(() => {
        const original = HTMLCanvasElement.prototype.toBlob
        HTMLCanvasElement.prototype.toBlob = function (callback, type) {
          window.finishPng = () => new Promise(resolve => {
            original.call(this, png => { callback(png); resolve() }, type)
          })
        }
        const createObjectUrl = URL.createObjectURL
        window.pngDownloads = 0
        URL.createObjectURL = function (blob) {
          if (blob.type === 'image/png') window.pngDownloads++
          return createObjectUrl.call(this, blob)
        }
      })
      await page.goto('/tier-lists/' + boardId)
      await button(page, 'Download PNG').click()
      await expect.poll(() => page.evaluate(() => typeof window.finishPng)).toBe('function')
      await page.getByRole('link', { name: /Back to Tier Lists/ }).click()
      await expect(page.getByRole('heading', { name: 'My Lists', exact: true })).toBeVisible()
      await page.evaluate(() => window.finishPng())
      expect(await page.evaluate(() => window.pngDownloads)).toBe(0)
    })
  })

  test('overview pages and recovers an uncertain create with one key', async ({ page, sandbox }) => {
    const state = mockBoards(sandbox)
    state.onCreate = () => state.create.length === 1 ? failure(503, 'service_unavailable') : null
    await page.goto('/tier-lists')
    await expect(page.getByRole('heading', { name: 'My Lists', exact: true })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Open After Hours' })).toBeVisible()
    await button(page, 'Load more tier lists').click()
    await expect(page.getByRole('link', { name: 'Open Weekend picks' })).toBeVisible()
    expect(state.cursors).toEqual([null, boardId])
    if (page.viewportSize().width > 1000) await capture(page, test.info(), '1440-light-overview', null, true)
    await page.getByRole('link', { name: 'Create Tier List' }).click()
    await page.getByLabel('Title', { exact: true }).fill('A new fictional board')
    await page.getByLabel('Description', { exact: false }).fill('An isolated review fixture.')
    await page.getByLabel('Games', { exact: true }).uncheck()
    await button(page, 'Create Tier List').click()
    await expect(page.locator('.tier-integration').getByRole('alert')).toContainText('Creation could not be confirmed')
    await expect(page.getByLabel('Title', { exact: true })).toBeDisabled()
    await button(page, 'Retry creation').click()
    await expect(page.getByRole('heading', { name: 'A new fictional board' })).toBeVisible()
    await expect(page.locator('.tier-lane h2')).toHaveText(['S', 'A', 'B', 'C', 'D', 'Unranked'])
    expect(state.create).toHaveLength(2)
    expect(state.create[0]).toEqual(state.create[1])
    expect(state.create[0].key).toMatch(/^[A-Za-z0-9_-]+$/)
    await button(page, 'Edit details').click()
    const remove = button(page, 'Delete tier list')
    await remove.click()
    await expect(dialog(page)).toContainText('“A new fictional board” and its rankings will be permanently deleted.')
    await page.keyboard.press('Escape')
    await expect(dialog(page)).toHaveCount(0)
    await expect(remove).toBeFocused()
    expect(state.deletes).toEqual([])
    await remove.click()
    await dialog(page).getByRole('button', { name: 'Delete tier list', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'My Lists', exact: true })).toBeVisible()
    expect(state.deletes).toEqual([{ revision: 1 }])
  })

  for (const [status, code, errorText] of [
    [403, 'forbidden', /do not have access/],
    [409, 'revision_conflict', /changed on the server/],
    [429, 'rate_limited', /try again/i],
    [500, 'service_unavailable', /changed on the server/],
  ]) {
    test(`Tier List deletion failure (${status}) keeps the board and restores focus`, async ({ page, sandbox }) => {
      const state = mockBoards(sandbox)
      const key = `DELETE ${root}/${boardId}`
      const pending = Promise.withResolvers()
      sandbox.apiResponses[key] = request => {
        state.deletes.push(request.postDataJSON())
        expect(request.headers()['x-csrf-token']).toBe('synthetic-complete-token')
        return pending.promise
      }
      await page.goto('/tier-lists/' + boardId)
      const heading = page.getByRole('heading', { name: 'After Hours', exact: true })
      await expect(heading).toBeVisible()
      await button(page, 'Edit details').click()
      const opener = button(page, 'Delete tier list')
      await opener.click()
      await page.keyboard.press('Escape')
      await expect(dialog(page)).toHaveCount(0)
      await expect(opener).toBeFocused()
      expect(state.deletes).toEqual([])

      await opener.click()
      await dialog(page).getByRole('button', { name: 'Delete tier list', exact: true }).click()
      try {
        await expect(dialog(page).getByRole('button', { name: 'Deleting…' })).toBeDisabled()
        await expect.poll(() => state.deletes).toEqual([{ revision: 1 }])
        if (status === 429) {
          for (let press = 1; press <= 5; press++) {
            await page.keyboard.press('Escape')
            await expect(dialog(page).and(page.locator(':modal')), `Escape press ${press}`).toBeVisible()
          }
          await page.keyboard.press('Enter')
        }
        expect(state.deletes).toHaveLength(1)
      } finally {
        pending.resolve(failure(status, code, status === 429 ? { 'Retry-After': '60' } : {}))
      }
      await expect(dialog(page)).toHaveCount(0)
      await expect(page.locator('.tier-integration').getByRole('alert')).toContainText(errorText)
      if (status === 403) await expect(opener).toBeFocused()
      else {
        await expect(opener).toBeDisabled()
        await expect(heading).toBeFocused()
      }
      await expect(page).toHaveURL('/tier-lists/' + boardId)
      await expect(lane(page, 'S').locator('article')).toHaveCount(3)
      expect(state.boards.has(boardId)).toBe(true)
      expect(state.deletes).toEqual([{ revision: 1 }])
    })
  }

  test('Library selection is local, Discover is explicit, Move restores focus, and Save reconciles', async ({ page, sandbox }) => {
    const state = mockBoards(sandbox)
    state.onSave = (_old, next) => { state.boards.set(boardId, next); return failure(503, 'service_unavailable') }
    await page.goto('/tier-lists/' + boardId)
    await expect(page.getByRole('heading', { name: 'After Hours' })).toBeVisible()
    await picker(page)
    await page.getByLabel('Search your Library').fill('Lantern')
    await dialog(page).getByRole('combobox', { name: 'Media type', exact: true }).selectOption('book')
    await button(page, 'Add The Lantern Atlas').click()
    await expect(button(page, 'The Lantern Atlas is in this Tier List')).toBeDisabled()
    expect(state.prepare).toEqual([])
    if (page.viewportSize().width === 390) await capture(page, test.info(), '390-light-picker', dialog(page), true)
    await page.getByRole('tab', { name: 'My Library' }).focus()
    await page.keyboard.press('ArrowRight')
    await expect(page.getByRole('tab', { name: 'Discover' })).toBeFocused()
    await page.getByLabel('Media category').selectOption('movie')
    await page.getByLabel('Search Discover').fill('Lantern')
    await button(page, 'Search').click()
    const choice = button(page, 'Add The Lantern Atlas to Unranked')
    await expect(choice).toBeVisible()
    expect(state.prepare).toEqual([])
    await choice.click()
    await expect(dialog(page).getByRole('status').last()).toContainText('added to Unranked')
    expect(state.prepare).toEqual([{ source: 'tmdb', mediaType: 'movie', sourceId: state.records.movie[0].sourceId }])
    expect(state.saves).toEqual([])
    await page.keyboard.press('Escape')
    await expect(page.locator('.tier-editor-controls').getByRole('button', { name: 'Add media' })).toBeFocused()
    const move = lane(page, 'Unranked').getByRole('button', { name: 'Move or remove The Lantern Atlas' }).first()
    await move.focus()
    await page.keyboard.press('Enter')
    await page.getByLabel('Destination tier').selectOption('a')
    await button(page, 'Move item').click()
    await expect(lane(page, 'A').getByRole('button', { name: 'Move or remove The Lantern Atlas' })).toBeFocused()
    await page.getByRole('link', { name: /Back to Tier Lists/ }).click()
    await expect(dialog(page)).toHaveAccessibleName('Leave with unsaved changes?')
    await button(page, 'Keep editing').click()
    await expect(lane(page, 'A')).toContainText('The Lantern Atlas')
    await button(page, 'Save').click()
    await expect(page.locator('.tier-save-row')).toContainText('Save confirmed')
    expect(state.saves).toHaveLength(1)
    expect(state.saves[0].revision).toBe(1)
    expect(sandbox.apiCalls).not.toContain('POST /api/v1/library')
  })

  test('invalid CSRF keeps the draft and revision until a manual Save', async ({ page, sandbox }) => {
    const state = mockBoards(sandbox)
    let token = 'original-token'
    const tokens = []
    sandbox.apiResponses['GET /api/v1/auth/csrf'] = request => {
      expect(request.headers()['x-account-id']).toBeUndefined()
      tokens.push(token)
      return ok({ csrfToken: token })
    }
    state.saveRejection = request => request.headers()['x-csrf-token'] !== token ? failure(403, 'invalid_csrf') : null
    await page.goto('/tier-lists/' + boardId)
    await button(page, 'Edit details').click()
    await page.getByLabel('Title', { exact: true }).fill('My unsaved title')
    await page.evaluate(async () => (await import('/src/services/apiClient.js')).refreshCsrfToken())
    token = 'rotated-token'

    await button(page, 'Save').click()
    await expect(page.locator('.tier-integration').getByRole('alert')).toContainText('Your draft is still here. Try saving again.')
    await expect(page.getByLabel('Title', { exact: true })).toHaveValue('My unsaved title')
    expect(state.boards.get(boardId).revision).toBe(1)
    expect(state.saves).toHaveLength(1)
    expect(tokens).toEqual(['original-token'])

    await button(page, 'Retry Save').click()
    await expect(page.locator('.tier-save-row')).toContainText('All changes saved')
    expect(tokens).toEqual(['original-token', 'rotated-token'])
    expect(state.saves).toHaveLength(2)
    expect(state.saves[1]).toEqual(state.saves[0])
    expect(state.saves[1].revision).toBe(1)
    expect(state.boards.get(boardId).revision).toBe(2)
  })

  test('revision conflict preserves the draft until explicit reload', async ({ page, sandbox }) => {
    const state = mockBoards(sandbox)
    state.onSave = old => {
      state.boards.set(boardId, { ...old, title: 'A newer version', revision: 2 })
      return failure(409, 'revision_conflict')
    }
    await page.goto('/tier-lists/' + boardId)
    await button(page, 'Edit details').click()
    await page.getByLabel('Title', { exact: true }).fill('My draft title')
    await button(page, 'Save').click()
    await expect(page.locator('.tier-integration').getByRole('alert')).toContainText('Your draft is still here')
    await expect(button(page, 'Retry Save')).toBeDisabled()
    await button(page, 'Compare versions').click()
    await expect(dialog(page)).toContainText('My draft title')
    await expect(dialog(page)).toContainText('A newer version')
    await button(page, 'Keep draft').click()
    await expect(page.getByRole('heading', { name: 'My draft title' })).toBeVisible()
    await button(page, 'Compare versions').click()
    await button(page, 'Discard draft and reload').click()
    await expect(page.getByRole('heading', { name: 'A newer version' })).toBeVisible()
    expect(state.saves).toHaveLength(1)
  })

  test('custom media validates, previews, moves, saves with provider items, edits and removes', async ({ page, sandbox }, info) => {
    const state = mockBoards(sandbox)
    const title = 'The Glass Orchard'
    const updatedTitle = 'The Glass Orchard Adaptation'
    const cover = 'https://ui-fixtures.invalid/orchard-cover.svg'
    const unavailableCover = 'https://ui-fixtures.invalid/unavailable-cover.png'
    const width = page.viewportSize().width
    sandbox.artwork[cover] = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 180"><rect width="120" height="180" fill="#253553"/><circle cx="60" cy="58" r="26" fill="#ffc17d"/><path d="M0 162 46 90 72 126 96 104 120 151V180H0Z" fill="#597c8a"/><text x="60" y="33" fill="white" font-family="sans-serif" font-size="10" text-anchor="middle">GLASS ORCHARD</text></svg>'
    sandbox.artwork[unavailableCover] = { contentType: 'text/plain', body: 'Synthetic non-image response' }
    const referrers = []
    page.on('request', request => {
      if ([cover, unavailableCover].includes(request.url())) referrers.push(request.headers().referer)
    })
    const manual = page.getByRole('tab', { name: 'Manual Add' })
    const panel = page.getByRole('tabpanel', { name: 'Manual Add' })
    const coverField = page.getByLabel('Cover image HTTPS URL (optional)', { exact: true })
    const titleField = dialog(page).getByLabel('Title', { exact: true })
    const yearField = page.getByLabel('Year (optional)', { exact: true })
    const typeField = page.getByRole('combobox', { name: 'Media type', exact: true })
    const customAction = name => button(page, 'Move or remove ' + name)
    async function fillNovel() {
      await titleField.fill(title)
      await typeField.selectOption('book')
      await yearField.fill('2024')
    }
    await page.goto('/tier-lists/' + boardId)
    await theme(page, 'light')
    await picker(page)
    await page.getByRole('tab', { name: 'My Library' }).focus()
    await page.keyboard.press('End')
    await expect(manual).toBeFocused()
    await expect(panel).toContainText('For web novels, choose Book.')
    await button(page, 'Add to Unranked').click()
    await expect(titleField).toBeFocused()
    await expect(panel).toContainText('Enter a title of 1 to 200 characters.')
    await expect(panel).toContainText('Select a media type allowed on this board.')
    await fillNovel()
    await yearField.fill('10000')
    await coverField.fill('https://127.0.0.1/art.png')
    await button(page, 'Add to Unranked').click()
    await expect(yearField).toBeFocused()
    await expect(panel).toContainText('Enter a whole year from 1 to 9999.')
    await expect(panel).toContainText('Enter an HTTPS image URL on a public hostname.')
    await expect(panel.getByText('No cover', { exact: true })).toBeVisible()
    await yearField.fill('2024')
    await coverField.fill(unavailableCover)
    await coverField.blur()
    await expect.poll(() => referrers.length).toBeGreaterThanOrEqual(1)
    await expect(panel.getByText('No cover', { exact: true })).toBeVisible()
    await coverField.fill(cover)
    await coverField.blur()
    await panel.getByRole('img', { name: 'Artwork for ' + title }).evaluate(image => image.decode())
    await expect(panel.getByRole('img')).toHaveAttribute('referrerpolicy', 'no-referrer')
    await checkLayout(page)
    await capture(page, info, width + '-light-manual-add', dialog(page), true)
    await button(page, 'Done').click()
    await theme(page, 'dark')
    await picker(page)
    await manual.click()
    await fillNovel()
    await checkLayout(page)
    await capture(page, info, width + '-dark-manual-add', dialog(page), true)
    await coverField.fill(cover)
    await coverField.blur()
    await button(page, 'Add to Unranked').click()
    await expect(dialog(page).getByRole('status').last()).toContainText('Save the board to keep it')
    await page.getByRole('tab', { name: 'My Library' }).click()
    await page.getByLabel('Search your Library').fill(title)
    await expect(dialog(page)).toContainText('No Library items match your filters.')
    expect(state.prepare).toEqual([])
    expect(state.saves).toEqual([])
    await button(page, 'Done').click()
    await expect(lane(page, 'Unranked').getByRole('article', { name: title, exact: true })).toBeVisible()
    await page.getByRole('link', { name: /Back to Tier Lists/ }).click()
    await expect(dialog(page)).toHaveAccessibleName('Leave with unsaved changes?')
    await button(page, 'Keep editing').click()
    await customAction(title).click()
    await page.getByLabel('Destination tier').selectOption('s')
    await page.getByLabel('Placement').selectOption('0')
    await button(page, 'Move item').click()
    await expect(lane(page, 'S').locator('h3').first()).toHaveText(title)
    if (info.project.name === 'desktop') {
      await customAction(title).locator('.tier-item-grip').hover()
      await page.mouse.down()
      const target = await lane(page, 'A').locator('.tier-lane-empty').boundingBox()
      await page.mouse.move(target.x + 20, target.y + 15, { steps: 12 })
      await page.mouse.move(target.x + 22, target.y + 17)
      await page.mouse.up()
      await expect(lane(page, 'A').getByRole('article', { name: title })).toBeVisible()
      await customAction(title).click()
      await page.getByLabel('Destination tier').selectOption('s')
      await page.getByLabel('Placement').selectOption('0')
      await button(page, 'Move item').click()
    }
    await button(page, 'Save').click()
    await expect(page.locator('.tier-save-row')).toContainText('All changes saved')
    const [custom, provider] = state.saves[0].tiers[0].items
    expect(custom).toEqual({ source: 'custom', mediaType: 'book', sourceId: expect.stringMatching(/^[\da-f-]{36}$/),
      title, year: 2024, artworkImage: cover })
    expect(provider).toEqual(identity(state.records.book[4]))
    await page.reload()
    await expect(lane(page, 'S').locator('h3').first()).toHaveText(title)
    const card = lane(page, 'S').getByRole('article', { name: title, exact: true })
    await theme(page, 'dark')
    if (info.project.name === 'mobile') await lane(page, 'S').getByRole('heading', { level: 2 }).evaluate(element => element.scrollIntoView({ block: 'start' }))
    await card.scrollIntoViewIfNeeded()
    await card.getByRole('img').evaluate(image => image.decode())
    await capture(page, info, width + '-dark-mixed-board', card, true)
    await theme(page, 'light')
    if (info.project.name === 'mobile') await lane(page, 'S').getByRole('heading', { level: 2 }).evaluate(element => element.scrollIntoView({ block: 'start' }))
    await capture(page, info, width + '-light-mixed-board', card, true)
    await customAction(title).click()
    await button(page, 'Edit metadata').click()
    await expect(dialog(page)).toHaveAccessibleName('Edit custom media')
    await expect(titleField).toHaveValue(title)
    await expect(yearField).toHaveValue('2024')
    await titleField.fill(updatedTitle)
    await typeField.selectOption('tv')
    await yearField.fill('')
    await coverField.fill('')
    await button(page, 'Apply changes').click()
    await expect(customAction(updatedTitle)).toBeFocused()
    await button(page, 'Save').click()
    await expect(page.locator('.tier-save-row')).toContainText('All changes saved')
    expect(state.saves[1].tiers[0].items[0]).toEqual({ ...custom, title: updatedTitle, mediaType: 'tv', year: null, artworkImage: null })
    await page.reload()
    await expect(lane(page, 'S').locator('h3').first()).toHaveText(updatedTitle)
    await expect(lane(page, 'S').getByRole('article', { name: updatedTitle }).getByText('No poster')).toBeVisible()
    await customAction(updatedTitle).click()
    await button(page, 'Remove from board').click()
    await button(page, 'Save').click()
    await expect(page.locator('.tier-save-row')).toContainText('All changes saved')
    await page.reload()
    await expect(lane(page, 'S').locator('h3').first()).toHaveText(state.records.book[4].title)
    await expect(customAction(updatedTitle)).toHaveCount(0)
    expect(sandbox.apiCalls).not.toContain('POST /api/v1/library')
    expect(referrers.length).toBeGreaterThan(1)
    expect(referrers.every(value => !value)).toBe(true)
  })

  test('a stale custom metadata save keeps the private draft for comparison and explicit reload', async ({ page, sandbox }) => {
    const state = mockBoards(sandbox)
    const custom = { source: 'custom', mediaType: 'book', sourceId: '57e31a84-5088-4fb4-b87d-20d811ddc45d',
      title: 'The Glass Orchard', year: 2024, artworkImage: null }
    const saved = state.boards.get(boardId)
    saved.unranked.push(custom)
    state.onSave = old => {
      state.boards.set(boardId, { ...old, revision: 2, unranked: [old.unranked[0], { ...custom, year: 2026 }] })
      return failure(409, 'revision_conflict')
    }
    await page.goto('/tier-lists/' + boardId)
    await button(page, 'Move or remove ' + custom.title).click()
    await button(page, 'Edit metadata').click()
    await page.getByLabel('Year (optional)', { exact: true }).fill('2025')
    await button(page, 'Apply changes').click()
    await button(page, 'Save').click()
    await expect(page.locator('.tier-integration').getByRole('alert')).toContainText('Your draft is still here')
    await button(page, 'Compare versions').click()
    await expect(dialog(page)).toContainText('Custom · 2025')
    await expect(dialog(page)).toContainText('Custom · 2026')
    await button(page, 'Discard draft and reload').click()
    await expect(lane(page, 'Unranked')).toContainText('Custom · 2026')
    expect(state.saves).toHaveLength(1)
  })

  test('Open Library requires a renewed exact Edition and never retries a preparation automatically', async ({ page, sandbox }) => {
    const state = mockBoards(sandbox)
    pilotCatalogue(sandbox)
    state.onPrepare = body => {
      if (state.prepare.length === 1) return failure(409, 'edition_unavailable')
      if (state.prepare.length === 2) return failure(429, 'rate_limited', { 'Retry-After': '1' })
      return ok({ ...body, title: 'The Lantern Atlas', artworkImage: null })
    }
    await page.goto('/tests/ui/tier-lists.html?board=' + boardId)
    await picker(page)
    await page.getByRole('tab', { name: 'Discover' }).click()
    await page.getByLabel('Media category').selectOption('book')
    await expect(page.getByLabel('Book provider')).toHaveValue('open-library')
    await page.getByLabel('Search Discover').fill('Lantern')
    await button(page, 'Search').click()
    const exact = button(page, 'Add The Lantern Atlas to Unranked')
    await expect(exact).toBeVisible()
    await exact.click()
    await expect(dialog(page).getByRole('alert')).toContainText('Edition could not be verified')
    await expect(exact).toHaveCount(0)
    await dialog(page).getByRole('button', { name: 'Search again' }).click()
    await expect(exact).toBeVisible()
    expect(sandbox.pilotRequests).toBe(2)
    expect(state.prepare).toHaveLength(1)
    await exact.click()
    await expect(dialog(page).getByRole('alert')).toContainText('Too many requests')
    await expect(exact).toBeEnabled()
    expect(state.prepare).toHaveLength(2)
    await exact.click()
    await expect(button(page, 'The Lantern Atlas is in this Tier List')).toBeDisabled()
    expect(state.prepare).toEqual(Array(3).fill({ source: 'open-library', mediaType: 'book', sourceId: 'OL202M' }))
    expect(state.saves).toEqual([])
  })

  test('logout waits for the dirty board decision and cancellation keeps the editor and session', async ({ page, sandbox }) => {
    const state = mockBoards(sandbox)
    await page.goto('/tier-lists/' + boardId)
    await editTitle(page, 'Dirty before logout')
    const account = page.getByRole('banner')
    const logout = button(account, 'Logout')
    await account.getByLabel('Account menu').click()
    await logout.click()
    await expect(dialog(page)).toHaveAccessibleName('Leave with unsaved changes?')
    expect(sandbox.apiCalls.filter(call => call === logoutCall)).toEqual([])
    await button(dialog(page), 'Keep editing').click()
    await expect(dialog(page)).toHaveCount(0)
    await expect(logout).toBeFocused()
    await expect(heading(page, 'Dirty before logout')).toBeVisible()
    await expect(page.getByLabel('Title', { exact: true })).toHaveValue('Dirty before logout')
    expect(state.state.authenticated).toBe(true)
    expect(sandbox.apiCalls.filter(call => call === logoutCall)).toEqual([])

    await logout.click()
    await button(dialog(page), 'Discard and leave').click()
    await expect(page).toHaveURL('/')
    await expect.poll(() => state.state.authenticated).toBe(false)
    expect(sandbox.apiCalls.filter(call => call === logoutCall)).toHaveLength(1)
    expect(state.saves).toEqual([])
  })

  test('browser Back during logout confirmation keeps the decision and sends exactly one confirmed logout', async ({ page, sandbox }) => {
    const state = mockBoards(sandbox)
    await page.goto('/tier-lists')
    await page.getByRole('link', { name: 'Open After Hours' }).click()
    await editTitle(page, 'Dirty while going back')
    const account = page.getByRole('banner')
    await account.getByLabel('Account menu').click()
    await button(account, 'Logout').click()
    await expect(dialog(page)).toHaveAccessibleName('Leave with unsaved changes?')
    const back = await page.evaluate(async () => {
      const { default: router } = await import('/src/router/index.js')
      return new Promise(resolve => {
        const stop = router.afterEach((to, from, failure) => {
          stop()
          resolve({ path: to.fullPath, refused: Boolean(failure) })
        })
        window.history.back()
      })
    })
    expect(back).toEqual({ path: '/tier-lists', refused: true })
    await expect(page).toHaveURL(`/tier-lists/${boardId}`)
    await expect(page.locator('.tier-editor-heading h1')).toHaveText('Dirty while going back')
    expect(sandbox.apiCalls.filter(call => call === logoutCall)).toEqual([])
    await button(dialog(page), 'Discard and leave').click()
    await expect(page).toHaveURL('/')
    await expect.poll(() => state.state.authenticated).toBe(false)
    expect(sandbox.apiCalls.filter(call => call === logoutCall)).toHaveLength(1)
    expect(state.saves).toEqual([])
  })

  test('logout during Save explains the block and requires another click after Save finishes', async ({ page, sandbox }) => {
    const state = mockBoards(sandbox)
    const pending = Promise.withResolvers()
    state.onSave = (_, saved) => pending.promise.then(() => {
      state.boards.set(boardId, saved)
      return ok(saved)
    })
    await page.goto(`/tier-lists/${boardId}`)
    await editTitle(page, 'Pending Save')
    await button(page, 'Save').click()
    await expect.poll(() => state.saves.length).toBe(1)
    const account = page.getByRole('banner')
    await account.getByLabel('Account menu').click()
    await button(account, 'Logout').click()
    await expect(account.getByRole('alert')).toHaveText('Wait for the current Tier List operation to finish, then log out again.')
    await expect(dialog(page)).toHaveCount(0)
    expect(sandbox.apiCalls.filter(call => call === logoutCall)).toEqual([])
    pending.resolve()
    await expect(page.getByText('All changes saved', { exact: true })).toBeVisible()
    expect(state.state.authenticated).toBe(true)
    expect(sandbox.apiCalls.filter(call => call === logoutCall)).toEqual([])
    await button(account, 'Logout').click()
    await expect(page).toHaveURL('/')
    await expect.poll(() => state.state.authenticated).toBe(false)
    expect(sandbox.apiCalls.filter(call => call === logoutCall)).toHaveLength(1)
  })

  for (const path of ['/tier-lists/' + boardId, '/']) {
    test(`logout takes one step without unsaved changes at ${path === '/' ? 'Home' : 'a clean board'}`, async ({ page, sandbox }) => {
      const state = mockBoards(sandbox)
      await page.goto(path)
      if (path !== '/') await expect(heading(page, 'After Hours')).toBeVisible()
      const account = page.getByRole('banner')
      await account.getByLabel('Account menu').click()
      await button(account, 'Logout').click()
      await expect(page).toHaveURL('/')
      await expect.poll(() => state.state.authenticated).toBe(false)
      await expect(dialog(page)).toHaveCount(0)
      expect(sandbox.apiCalls.filter(call => call === logoutCall)).toHaveLength(1)
    })
  }

  test('session expiry during Save hides the draft and restores it for a manual retry', async ({ page, sandbox }) => {
    const state = mockBoards(sandbox)
    state.onSave = () => failure(401, 'unauthenticated')
    await page.goto('/tier-lists/' + boardId)
    const privateTitle = 'Private unsaved name'
    await editTitle(page, privateTitle)
    await button(page, 'Save').click()
    await expectHiddenDraft(page, privateTitle)
    const browserState = await page.evaluate(async () => ({ url: location.href,
      storage: { ...localStorage, ...sessionStorage }, databases: await indexedDB.databases() }))
    expect(JSON.stringify(browserState)).not.toContain(privateTitle)
    expect(browserState.databases).toEqual([])

    const savedBoard = state.boards.get(boardId)
    const freshRead = Promise.withResolvers()
    sandbox.apiResponses[boardRead] = request => {
      expect(request.headers()['x-account-id']).toBe(state.state.user.id)
      return freshRead.promise
    }
    await loginToTierLists(page, state.state.user.email)
    await expect(page.getByText(privateTitle, { exact: true })).toHaveCount(0)
    await continueDraft(page).click()
    await expect(heading(page, 'Loading tier list…')).toBeVisible()
    await expect(page.getByText(privateTitle, { exact: true })).toHaveCount(0)
    freshRead.resolve(ok(savedBoard))
    await expect(heading(page, privateTitle)).toBeVisible()
    await expect(page.getByText('Unsaved changes', { exact: true })).toBeVisible()
    expect(state.saves).toHaveLength(1)

    state.onSave = null
    await button(page, 'Save').click()
    await expect(page.getByText('All changes saved', { exact: true })).toBeVisible()
    expect(state.saves.map(({ revision }) => revision)).toEqual([1, 1])
  })

  test('opening Edit cover on a dirty board handles a private PNG 401 and preserves the draft', async ({ page, sandbox }) => {
    const state = mockBoards(sandbox)
    const coverId = 'd'.repeat(32)
    Object.assign(state.boards.get(boardId), { coverId, coverMode: 'custom', customCoversEnabled: true })
    let expired = false
    sandbox.apiResponses[`GET ${root}/${boardId}/cover/${coverId}`] = request => {
      expect(request.headers()['x-account-id']).toBe(state.state.user.id)
      if (expired) return { status: 404, body: '' }
      expired = true
      return failure(401, 'unauthenticated')
    }
    await page.goto('/tier-lists/' + boardId)
    const title = 'Unsaved before opening cover'
    await editTitle(page, title)
    expect(expired).toBe(false)
    await button(page, 'Edit cover').click()
    await expectHiddenDraft(page, title)
    expect(expired).toBe(true)
    await loginToTierLists(page, state.state.user.email)
    await continueDraft(page).click()
    await expect(heading(page, title)).toBeVisible()
    expect(state.saves).toEqual([])
  })

  test('sharing 401 recovers into comparison when the server revision changed', async ({ page, sandbox }) => {
    const state = mockBoards(sandbox)
    sandbox.apiResponses[shareRead] = failure(401, 'unauthenticated')
    await page.goto('/tier-lists/' + boardId)
    const title = 'Unsaved before sharing settings'
    await editTitle(page, title)
    await page.getByText('Sharing settings', { exact: true }).click()
    await expectHiddenDraft(page, title)
    Object.assign(state.boards.get(boardId), { revision: 2, title: 'Newer server title' })
    await loginToTierLists(page, state.state.user.email)
    await continueDraft(page).click()
    await button(page, 'Compare versions').click()
    await expect(dialog(page)).toContainText(title)
    await expect(dialog(page)).toContainText('Newer server title')
    await button(dialog(page), 'Keep draft').click()
    await expect(button(page, 'Retry Save')).toBeDisabled()
    await button(page, 'Compare versions').click()
    await button(dialog(page), 'Discard draft and reload').click()
    await expect(heading(page, 'Newer server title')).toBeVisible()
    expect(state.saves).toEqual([])
  })

  test('a held draft makes other boards read-only and blocks creation across another expiry', async ({ page, sandbox }) => {
    const state = mockBoards(sandbox)
    const otherRead = `GET ${root}/${secondId}`
    sandbox.apiResponses[shareRead] = failure(401, 'unauthenticated')
    await page.goto(`/tier-lists/${boardId}`)
    const title = 'The first draft survives'
    await editTitle(page, title)
    await page.getByText('Sharing settings', { exact: true }).click()
    await expectHiddenDraft(page, title)
    await loginToTierLists(page, state.state.user.email)

    await page.getByRole('button', { name: 'Load more tier lists' }).click()
    await page.getByRole('link', { name: 'Open Weekend picks' }).click()
    await expect(heading(page, 'Weekend picks')).toBeVisible()
    await expect(continueDraft(page)).toBeVisible()
    await expect(button(page, 'Edit details')).toBeDisabled()
    await expect(button(page, 'Configure tiers')).toBeDisabled()
    await expect(button(page, 'Save')).toBeDisabled()
    await expect(page.getByText(title, { exact: true })).toHaveCount(0)

    // Navigeer direct binnen hetzelfde tabblad, zodat het concept in het geheugen blijft.
    await page.evaluate(async () => (await import('/src/router/index.js')).default.push('/tier-lists/new'))
    await expect(heading(page, 'Create Tier List')).toBeVisible()
    await expect(continueDraft(page)).toBeVisible()
    await expect(page.getByLabel('Title', { exact: true })).toHaveCount(0)
    expect(state.create).toEqual([])
    sandbox.apiResponses[otherRead] = failure(401, 'unauthenticated')
    await page.evaluate(async id => (await import('/src/router/index.js')).default.push(`/tier-lists/${id}`), secondId)
    await expectHiddenDraft(page, title)

    await loginToTierLists(page, state.state.user.email)
    await continueDraft(page).click()
    await expect(heading(page, title)).toBeVisible()
    await expect(page.getByText('Unsaved changes', { exact: true })).toBeVisible()
    expect(state.saves).toEqual([])
  })

  test('a recovery read returning 401 keeps the draft hidden through the next sign-in', async ({ page, sandbox }) => {
    const state = mockBoards(sandbox)
    sandbox.apiResponses[shareRead] = failure(401, 'unauthenticated')
    await page.goto(`/tier-lists/${boardId}`)
    const title = 'Private through a recovery 401'
    await editTitle(page, title)
    await page.getByText('Sharing settings', { exact: true }).click()
    await expectHiddenDraft(page, title)

    const loadSaved = sandbox.apiResponses[boardRead]
    sandbox.apiResponses[boardRead] = failure(401, 'unauthenticated')
    await loginToTierLists(page, state.state.user.email)
    await continueDraft(page).click()
    await expectHiddenDraft(page, title)

    sandbox.apiResponses[boardRead] = loadSaved
    await loginToTierLists(page, state.state.user.email)
    await continueDraft(page).click()
    await expect(heading(page, title)).toBeVisible()
    expect(state.saves).toEqual([])
  })

  test('a 503 logout keeps the same session and lets the user continue the held draft', async ({ page, sandbox }) => {
    const state = mockBoards(sandbox)
    sandbox.apiResponses[shareRead] = failure(401, 'unauthenticated')
    sandbox.apiResponses[logoutCall] = failure(503, 'unavailable')
    await page.goto(`/tier-lists/${boardId}`)
    const title = 'Draft during a failed logout'
    await editTitle(page, title)
    await page.getByText('Sharing settings', { exact: true }).click()
    await expectHiddenDraft(page, title)
    await loginToTierLists(page, state.state.user.email)
    const account = page.getByRole('banner')
    await account.getByLabel('Account menu').click()
    await button(account, 'Logout').click()
    await expect(page).toHaveURL('/')
    await expect(account.getByRole('alert')).toHaveText('Synthetic fixture error.')
    expect(state.state.authenticated).toBe(true)
    expect(sandbox.apiCalls.filter(call => call === logoutCall)).toHaveLength(1)
    await overviewFromHome(page)
    await continueDraft(page).click()
    await expect(heading(page, title)).toBeVisible()
  })

  for (const action of ['different account', 'Profile logout', 'unavailable board']) {
    test(`held draft is discarded after ${action}`, async ({ page, sandbox }) => {
      const state = mockBoards(sandbox)
      const owner = state.state.user
      sandbox.apiResponses[shareRead] = failure(401, 'unauthenticated')
      await page.goto('/tier-lists/' + boardId)
      const title = 'Held draft to discard'
      await editTitle(page, title)
      await page.getByText('Sharing settings', { exact: true }).click()
      await expectHiddenDraft(page, title)

      if (action === 'different account') {
        state.state.user = { ...owner, id: '202', email: 'other@example.test' }
        state.missing.add(boardId)
        await loginToTierLists(page, state.state.user.email)
        await expect(continueDraft(page)).toHaveCount(0)
        await expect(page.getByText(title, { exact: true })).toHaveCount(0)
      } else {
        await loginToTierLists(page, owner.email)
        await expect(continueDraft(page)).toBeVisible()
      }

      if (action === 'unavailable board') {
        state.missing.add(boardId)
        await continueDraft(page).click()
        await expect(heading(page, 'Tier list unavailable')).toBeVisible()
        await expect(page.getByText(title, { exact: true })).toHaveCount(0)
        await button(page, 'Discard draft').click()
        await page.getByRole('link', { name: 'Back to Tier Lists' }).click()
      } else {
        const account = page.getByRole('banner')
        await account.getByLabel('Account menu').click()
        await account.getByRole('link', { name: 'Account settings' }).click()
        await button(page.locator('.profile-card'), 'Logout').click()
        await expect(page).toHaveURL('/')
        await expect.poll(() => state.state.authenticated).toBe(false)
        expect(sandbox.apiCalls.filter(call => call === logoutCall)).toHaveLength(1)
        state.state.user = owner
        state.missing.delete(boardId)
        await overviewFromHome(page)
        await loginToTierLists(page, owner.email)
      }
      await expect(continueDraft(page)).toHaveCount(0)
      expect(state.saves).toEqual([])
    })
  }

  test('closing an in-flight picker rejects the late prepared response', async ({ page, sandbox }) => {
    const state = mockBoards(sandbox)
    let release
    state.onPrepare = body => new Promise(resolve => { release = () => resolve(ok({ ...body, title: 'Late pick', artworkImage: null })) })
    await page.goto('/tier-lists/' + boardId)
    await picker(page)
    await page.getByRole('tab', { name: 'Discover' }).click()
    await page.getByLabel('Search Discover').fill('Lantern')
    await button(page, 'Search').click()
    await button(page, 'Add The Lantern Atlas to Unranked').click()
    await expect.poll(() => state.prepare.length).toBe(1)
    await button(page, 'Done').click()
    const result = page.waitForResponse(response => response.url().endsWith('/media/prepare'))
    release()
    await result
    await expect(lane(page, 'Unranked')).not.toContainText('Late pick')
    expect(state.saves).toEqual([])
  })

  test('desktop pointer drag reorders cards within a tier and saves the revision', async ({ page, sandbox }, info) => {
    test.skip(info.project.name === 'mobile', 'Desktop drag interaction')
    const state = mockBoards(sandbox)
    await page.goto('/tier-lists/' + boardId)
    const cards = lane(page, 'S').locator('.tier-media-type')
    const types = () => cards.evaluateAll(elements => elements.map(element => element.dataset.type))
    await expect.poll(types).toEqual(['book', 'game', 'movie'])
    const source = lane(page, 'S').getByRole('article').first()
    const target = lane(page, 'S').getByRole('article').last()
    await source.locator('.tier-item-grip').hover()
    const box = await target.boundingBox()
    await page.mouse.down()
    await page.mouse.move(box.x + box.width - 14, box.y + box.height / 2, { steps: 12 })
    await page.mouse.move(box.x + box.width - 12, box.y + box.height / 2)
    await page.mouse.up()
    await expect.poll(types).toEqual(['game', 'movie', 'book'])
    expect(state.saves).toHaveLength(0)
    await button(page, 'Save').click()
    await expect(page.locator('.tier-save-row')).toContainText('All changes saved')
    expect(state.boards.get(boardId).revision).toBe(2)
    expect(state.saves[0].tiers[0].items).toEqual([state.records.game[1], state.records.movie[1], state.records.book[4]].map(identity))
  })

  test('desktop drag and tier edits preserve ordering through Save', async ({ page, sandbox }, info) => {
    test.skip(info.project.name === 'mobile', 'Desktop drag interaction')
    const state = mockBoards(sandbox)
    const title = state.records.game[1].title
    await page.goto('/tier-lists/' + boardId)
    const move = lane(page, 'S').getByRole('article', { name: title, exact: true })
      .filter({ has: page.locator('.tier-media-type[data-type="game"]') })
      .getByRole('button', { name: 'Move or remove ' + title, exact: true })
    await move.locator('.tier-item-grip').hover()
    await page.mouse.down()
    const target = await lane(page, 'A').locator('.tier-lane-empty').boundingBox()
    await page.mouse.move(target.x + 20, target.y + 15, { steps: 12 })
    await page.mouse.move(target.x + 22, target.y + 17)
    await page.mouse.up()
    await expect(lane(page, 'A').getByRole('article', { name: title })).toBeVisible()
    await button(page, 'Configure tiers').click()
    await page.locator('#name-a').fill('Favorites')
    await dialog(page).locator('#color-a').selectOption('Violet')
    await button(page, 'Move tier Favorites up').click()
    await expect(page.locator('#name-a')).toBeFocused()
    await button(page, 'Remove tier S').click()
    await button(page, 'Remove and move items').click()
    await button(page, 'Done').click()
    await expect(lane(page, 'Unranked').locator('h3')).toHaveText([
      state.records.book[1].title, state.records.book[4].title, state.records.movie[1].title,
    ])
    await button(page, 'Save').click()
    await expect(page.locator('.tier-save-row')).toContainText('All changes saved')
    expect(state.saves[0].tiers[0]).toEqual({ key: 'a', name: 'Favorites', color: 'Violet', items: [identity(state.records.game[1])] })
    expect(state.saves[0].removedItems).toBeUndefined()
  })

  for (const width of [1440, 768, 390, 320]) {
    test('responsive review at ' + width + 'px', async ({ page, sandbox }, info) => {
      const mobile = width < 500
      test.skip(info.project.name !== (mobile ? 'mobile' : 'desktop'), 'Viewport belongs to the other project.')
      await page.setViewportSize({ width, height: width === 320 ? 740 : mobile ? 844 : width === 768 ? 1024 : 900 })
      const state = mockBoards(sandbox)
      await page.goto('/tier-lists/' + boardId)
      await expect(page.getByRole('heading', { name: 'After Hours' })).toBeVisible()
      await checkLayout(page)
      if (mobile) {
        await expect(page.getByRole('navigation', { name: 'Mobile navigation' }).getByRole('link')).toHaveText(['Home', 'Discover', 'Library', 'Lists', 'Community'])
        await expect(page.getByLabel('Account menu')).toBeVisible()
      }
      const prefix = String(width)
      await capture(page, info, prefix + '-light-editor', null, true)
      await theme(page, 'dark')
      await capture(page, info, prefix + '-dark-editor', null, true)
      const title = state.records.book[4].title
      const move = button(page, 'Move or remove ' + title)
      await move.click()
      await expect(dialog(page)).toContainText(title)
      const box = await dialog(page).boundingBox()
      expect(box.width).toBeLessThanOrEqual(width)
      if (width === 320) await capture(page, info, '320-dark-move', dialog(page), true)
      await page.keyboard.press('Escape')
      await expect(move).toBeFocused()
      await picker(page)
      await page.getByRole('tab', { name: 'Manual Add' }).click()
      await expect(page.getByRole('tabpanel', { name: 'Manual Add' })).toBeVisible()
      await checkLayout(page)
      await page.keyboard.press('Escape')
    })
  }
})
