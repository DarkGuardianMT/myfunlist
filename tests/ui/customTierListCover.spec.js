import { test, expect, capture, checkLayout } from './fixtures.js'
import { fullApp } from './fullAppFixture.js'

const enabled = process.env.MYFUNLIST_UI_TEST_TIER_LISTS === 'true'
const id = '45'
const root = '/api/v1/tier-lists/' + id
const custom = root + '/custom-cover'
const date = '2026-11-22T10:30:00.000000Z'
const automaticId = 'a'.repeat(32)
const customId = 'c'.repeat(32)
const ok = data => ({ json: { data } })

async function image(page, type = 'image/png') {
  const serialized = await page.evaluate(async type => {
    const canvas = document.createElement('canvas')
    canvas.width = 1200
    canvas.height = 850
    const paint = canvas.getContext('2d')
    const sky = paint.createLinearGradient(0, 0, 0, 850)
    sky.addColorStop(0, '#243252')
    sky.addColorStop(0.64, '#d0897c')
    sky.addColorStop(1, '#f4c18a')
    paint.fillStyle = sky
    paint.fillRect(0, 0, 1200, 850)
    paint.fillStyle = '#ffdb99'
    paint.beginPath()
    paint.arc(890, 360, 103, 0, Math.PI * 2)
    paint.fill()
    for (const [ground, shade, peak] of [[630, '#835b76', 400], [740, '#405768', 420], [850, '#203e49', 495]]) {
      paint.fillStyle = shade
      paint.beginPath()
      paint.moveTo(0, ground)
      paint.lineTo(340, peak)
      paint.lineTo(585, ground - 100)
      paint.lineTo(755, ground - 180)
      paint.lineTo(1200, ground)
      paint.lineTo(1200, 850)
      paint.lineTo(0, 850)
      paint.fill()
    }
    return canvas.toDataURL(type).split(',')[1]
  }, type)
  return { name: 'synthetic-landscape.' + type.split('/')[1], mimeType: type, buffer: Buffer.from(serialized, 'base64') }
}

async function setup(page, sandbox, boardOverrides = {}) {
  fullApp(sandbox)
  const fixture = await image(page)
  const board = {
    id, title: 'Weekend cinema', description: 'A synthetic collection for cover testing.',
    allowedTypes: ['movie'], revision: 1, createdAt: date, updatedAt: date,
    customCoversEnabled: true, coverMode: 'automatic', coverId: automaticId, coverSources: [],
    tiers: [{ key: 'top', name: 'Top', color: 'Amber', items: [] }], unranked: [],
    ...boardOverrides,
  }
  sandbox.apiResponses['GET ' + root] = () => ok(board)
  sandbox.apiResponses['GET ' + root + '/cover/' + automaticId] = { contentType: 'image/png', body: fixture.buffer }
  await page.goto('/tier-lists/' + id)
  return { board, fixture }
}

test.describe('isolated custom Tier List covers', () => {
  test.skip(!enabled, 'Opt in to the browser-only Tier Lists integration flag.')

  test('validates, crops, cancels, saves, replaces and resets with the board draft intact', async ({ page, context, sandbox }, info) => {
    const { board, fixture } = await setup(page, sandbox)
    const trigger = page.getByRole('button', { name: 'Edit cover' })
    const modal = page.getByRole('dialog', { name: 'Edit cover' })
    const choose = modal.locator('input[type=file]')
    const save = modal.getByRole('button', { name: 'Save cover' })
    const requests = []
    sandbox.apiResponses['PUT ' + custom] = request => {
      const headers = request.headers()
      expect(headers['x-account-id']).toBe('101')
      expect(headers['x-csrf-token']).toBe('synthetic-complete-token')
      expect(headers['x-tier-list-revision']).toBe(String(board.revision))
      expect(headers['content-type']).toBe('image/png')
      const data = request.postDataBuffer()
      expect([data.readUInt32BE(16), data.readUInt32BE(20)]).toEqual([960, 540])
      expect(data.length).toBeLessThanOrEqual(1024 * 1024)
      expect(data.equals(fixture.buffer)).toBe(false)
      requests.push(data)
      if (requests.length === 2) return { status: 409, json: { error: { code: 'custom_cover_limit', message: 'Custom cover storage is full.' } } }
      if (requests.length === 3) return { status: 429, headers: { 'Retry-After': '78900' },
        json: { error: { code: 'rate_limited', message: 'Try again later.' } } }
      const coverId = requests.length === 1 ? customId : 'd'.repeat(32)
      Object.assign(board, { coverId, coverMode: 'custom', revision: board.revision + 1 })
      sandbox.apiResponses['GET ' + root + '/cover/' + coverId] = { contentType: 'image/png', body: data }
      return ok({ coverId, coverMode: board.coverMode, revision: board.revision })
    }
    sandbox.apiResponses['DELETE ' + custom] = request => {
      expect(request.postData()).toBeNull()
      expect(request.headers()['x-tier-list-revision']).toBe(String(board.revision))
      Object.assign(board, { coverId: null, coverMode: 'automatic', revision: board.revision + 1 })
      return ok({ coverId: null, coverMode: 'automatic', revision: board.revision })
    }
    sandbox.apiResponses['PUT ' + root + '/cover'] = request => {
      expect(request.headers()['x-tier-list-revision']).toBe('4')
      board.coverId = automaticId
      return ok({ coverId: automaticId })
    }
    await page.getByRole('button', { name: 'Edit details' }).click()
    await page.getByLabel('Title', { exact: true }).fill('Unsaved fictional title')
    await trigger.click()
    await expect(modal.getByText('Current cover · Automatic')).toBeVisible()
    await expect(modal.getByText('Custom covers are visible only to you', { exact: false })).toBeVisible()
    await expect(choose).toBeHidden()
    await choose.setInputFiles({ name: 'fixture.svg', mimeType: 'image/svg+xml', buffer: Buffer.from('<svg/>') })
    await expect(modal.getByRole('alert')).toContainText('valid static JPEG, PNG or WebP')
    await choose.setInputFiles({ ...fixture, buffer: Buffer.alloc(10 * 1024 * 1024 + 1) })
    await expect(modal.getByRole('alert')).toContainText('up to 10 MiB')
    const [chooser] = await Promise.all([
      page.waitForEvent('filechooser'), modal.getByRole('button', { name: 'Choose image' }).click(),
    ])
    await chooser.setFiles(fixture)
    const preview = modal.getByRole('img', { name: '16 by 9 cover crop' })
    await expect(preview).toBeVisible()
    const vertical = modal.getByRole('slider', { name: 'Vertical position' })
    await vertical.press('End')
    await expect(vertical).toHaveValue('100')
    await modal.getByRole('slider', { name: 'Zoom' }).press('ArrowRight')
    await expect(modal.getByRole('slider', { name: 'Zoom' })).toHaveValue('101')
    await preview.scrollIntoViewIfNeeded()
    const box = await preview.boundingBox()
    const x = box.x + box.width / 2
    const y = box.y + box.height / 2
    if (info.project.name === 'mobile') {
      const cdp = await context.newCDPSession(page)
      await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] })
      await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x, y: y + 24 }] })
      await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] })
      await cdp.detach()
    } else {
      await page.mouse.move(x, y)
      await page.mouse.down()
      await page.mouse.move(x, y + 24, { steps: 4 })
      await page.mouse.up()
    }
    await expect(vertical).not.toHaveValue('100')
    await checkLayout(page)
    await capture(page, info, 'custom-crop-light', preview, true)
    await page.keyboard.press('Escape')
    await expect(trigger).toBeFocused()
    expect(requests).toHaveLength(0)
    await page.getByRole('button', { name: 'Switch to dark mode' }).filter({ visible: true }).click()
    await trigger.click()
    await choose.setInputFiles(await image(page, 'image/jpeg'))
    await expect(preview).toBeVisible()
    await capture(page, info, 'custom-crop-dark', preview, true)
    await save.click()
    await expect(modal).toHaveCount(0)
    await expect(trigger).toBeFocused()
    await expect(page.getByText('Unsaved changes', { exact: true })).toBeVisible()
    expect(sandbox.apiCalls).not.toContain('PUT ' + root)
    await trigger.click()
    await expect(modal.getByText('Current cover · Custom')).toBeVisible()
    const existing = modal.locator('img.tier-list-cover')
    await expect(existing).toHaveAttribute('src', root + '/cover/' + customId)
    await choose.setInputFiles(await image(page, 'image/webp'))
    await save.click()
    await expect(modal.getByRole('alert')).toHaveText('Custom cover storage is full.')
    await expect(existing).toHaveAttribute('src', root + '/cover/' + customId)
    await save.click()
    await expect(modal.getByRole('alert')).toContainText('22 hr')
    await save.click()
    await expect(trigger).toBeFocused()
    await trigger.click()
    await choose.setInputFiles(fixture)
    await expect(preview).toBeVisible()
    await page.evaluate(() => {
      const original = HTMLCanvasElement.prototype.toBlob
      window.coverEncodeAttempts = 0
      window.restoreCoverEncoder = () => { HTMLCanvasElement.prototype.toBlob = original }
      HTMLCanvasElement.prototype.toBlob = function (callback) {
        window.coverEncodeAttempts++
        callback(new Blob([new Uint8Array(1024 * 1024 + 1)], { type: 'image/png' }))
      }
    })
    await save.click()
    await expect(modal.getByRole('alert')).toContainText('could not fit within 1 MiB')
    expect(await page.evaluate(() => window.coverEncodeAttempts)).toBe(4)
    expect(requests).toHaveLength(4)
    await expect(existing).toHaveAttribute('src', root + '/cover/' + 'd'.repeat(32))
    await page.evaluate(() => window.restoreCoverEncoder())
    await modal.getByRole('button', { name: 'Reset to automatic cover' }).click()
    await expect(trigger).toBeFocused()
    await expect.poll(() => sandbox.apiCalls.includes('PUT ' + root + '/cover')).toBe(true)
    await expect(page.getByRole('heading', { name: 'Unsaved fictional title' })).toBeVisible()
    await page.getByLabel('Title', { exact: true }).fill(board.title)
    await expect(page.getByText('No unsaved changes', { exact: true })).toBeVisible()
  })

  test('discards an encoded crop if the account switches, and hides editing when disabled', async ({ page, sandbox }) => {
    const { fixture, board } = await setup(page, sandbox, { customCoversEnabled: false })
    await expect(page.getByRole('heading', { name: 'Weekend cinema' })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Edit cover' })).toHaveCount(0)
    board.customCoversEnabled = true
    await page.reload()
    await page.getByRole('button', { name: 'Edit cover' }).click()
    const modal = page.getByRole('dialog', { name: 'Edit cover' })
    await modal.locator('input[type=file]').setInputFiles(fixture)
    await expect(modal.getByRole('img', { name: '16 by 9 cover crop' })).toBeVisible()
    await page.evaluate(() => {
      const original = HTMLCanvasElement.prototype.toBlob
      HTMLCanvasElement.prototype.toBlob = function (callback, ...args) {
        window.completeCrop = () => new Promise(resolve => original.call(this, png => { callback(png); resolve() }, ...args))
      }
    })
    await modal.getByRole('button', { name: 'Save cover' }).click()
    await expect(modal.getByRole('status')).toHaveText('Preparing cover…')
    sandbox.apiResponses['GET ' + root] = { status: 404, json: { error: { code: 'tier_list_not_found' } } }
    await page.evaluate(async () => {
      const { currentUser } = await import('/src/composables/authState.js')
      currentUser.value = { ...currentUser.value, id: '98' }
    })
    await expect(modal).toHaveCount(0)
    await page.evaluate(() => window.completeCrop())
    expect(sandbox.apiCalls).not.toContain('PUT ' + custom)
  })

  test('removes a private cover with uploads paused and keeps the safe fallback at capacity', async ({ page, sandbox }) => {
    const { board, fixture } = await setup(page, sandbox, { customCoversEnabled: false, coverMode: 'custom', coverId: customId })
    sandbox.apiResponses['GET ' + root + '/cover/' + customId] = { contentType: 'image/png', body: fixture.buffer }
    sandbox.apiResponses['DELETE ' + custom] = request => {
      expect(request.headers()['x-tier-list-revision']).toBe('1')
      expect(request.headers()['x-account-id']).toBe('101')
      Object.assign(board, { coverId: null, coverMode: 'automatic', revision: 2 })
      return ok({ coverId: null, coverMode: 'automatic', revision: 2 })
    }
    sandbox.apiResponses['PUT ' + root + '/cover'] = {
      status: 409, json: { error: { code: 'global_cover_capacity', message: 'Tier List cover storage is full.' } },
    }
    sandbox.apiResponses['PUT ' + root] = request => {
      Object.assign(board, request.postDataJSON(), { revision: 3 })
      return ok(board)
    }
    sandbox.apiResponses['GET /api/v1/tier-lists'] = () => ok({ boards: [{ ...board, itemCount: 0 }], nextCursor: null })
    await page.getByRole('button', { name: 'Remove custom cover' }).click()
    const modal = page.getByRole('dialog', { name: 'Remove custom cover' })
    await expect(modal.getByText('Custom uploads are paused.', { exact: false })).toBeVisible()
    await expect(modal.locator('.tier-list-cover')).toHaveJSProperty('naturalWidth', 1200)
    await expect(modal.locator('input[type=file]')).toHaveCount(0)
    await expect(modal.getByRole('button', { name: 'Save cover' })).toHaveCount(0)
    await modal.getByRole('button', { name: 'Reset to automatic cover' }).click()
    await expect(modal).toHaveCount(0)
    await expect(page.getByRole('heading', { name: 'Weekend cinema' })).toBeFocused()
    await expect(page.getByText(/Tier List cover storage is full/)).toBeVisible()
    await expect(page.getByRole('button', { name: 'Retry cover' })).toHaveCount(0)
    await page.getByRole('button', { name: 'Edit details' }).click()
    await page.getByLabel('Title', { exact: true }).fill('Updated board')
    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(page.getByText('All changes saved')).toBeVisible()
    await expect(page.getByText(/Tier List cover storage is full/)).toBeVisible()
    await page.getByRole('link', { name: /Back to Tier Lists/ }).click()
    const card = page.getByRole('link', { name: 'Open Updated board' })
    await expect(card.locator('.tier-board-art-empty')).toBeVisible()
    await expect(card.locator('.tier-list-cover')).toHaveCount(0)
    expect(sandbox.apiCalls.filter(call => call === 'PUT ' + root + '/cover')).toHaveLength(1)
  })

  test('shared views show the board and safe collage without fetching any custom cover', async ({ page, sandbox }) => {
    fullApp(sandbox, false)
    const owner = { username: 'fictional_reader', displayName: 'Fictional Reader' }
    const token = 'e'.repeat(64)
    const item = { source: 'google-books', mediaType: 'book', sourceId: 'fixture', title: 'The Lantern Atlas',
      artworkImage: 'https://ui-fixtures.invalid/cover.svg' }
    const card = { title: 'Public reading board', description: 'Synthetic sharing fixture.', owner,
      shareToken: token, itemCount: 1, tierColors: ['Amber'], artwork: [item], coverId: null, coverSources: [] }
    sandbox.apiResponses['GET /api/v1/community'] = request => ok({
      items: new URL(request.url()).searchParams.get('kind') === 'tier-lists' ? [card] : [],
      nextPage: null, tierListsEnabled: true,
    })
    sandbox.apiResponses['GET /api/v1/shared/tier-lists'] = request => {
      expect(request.headers()['x-list-share-token']).toBe(token)
      return ok({ title: card.title, description: card.description, visibility: 'public', coverId: null,
        tiers: [{ name: 'Top', color: 'Amber', items: [item] }], unranked: [] })
    }
    await page.goto('/community')
    await page.getByRole('tab', { name: 'Tier Lists' }).click()
    const link = page.getByRole('link', { name: /Public reading board/ })
    await expect(link.locator('.media-artwork')).toHaveCount(1)
    await expect(link.locator('.tier-list-cover')).toHaveCount(0)
    await link.click()
    await expect(page.getByRole('heading', { name: card.title })).toBeVisible()
    await expect(page.getByText(item.title)).toBeVisible()
    await expect(page.getByRole('button', { name: 'Edit cover' })).toHaveCount(0)
    expect(sandbox.apiCalls.some(call => call.includes('/cover/'))).toBe(false)
  })
})
