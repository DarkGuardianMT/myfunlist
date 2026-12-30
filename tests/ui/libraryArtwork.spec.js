import { expect, test } from './fixtures.js'
import { fullApp } from './fullAppFixture.js'

const artworkOrigin = 'https://ui-fixtures.invalid/lazy-rawg-'

for (const filter of ['All', 'Games']) {
  test(`Library ${filter} defers off-screen RAWG artwork until scrolling`, async ({ page, sandbox }, info) => {
    const { state, records } = fullApp(sandbox)
    const template = records.game[0]
    const covers = Array.from({ length: 200 }, (_, index) => `${artworkOrigin}${index}.jpg`)
    const artwork = sandbox.artwork[template.coverImage]
    const book = state.library.find(item => item.media.mediaType === 'book')
    state.library = [book, ...covers.map((coverImage, index) => {
      const sourceId = String(5000 + index)
      sandbox.artwork[coverImage] = artwork
      return {
        media: { ...template, sourceId, coverImage, title: `Synthetic game ${index + 1}` },
        userMedia: { id: sourceId, mediaKey: `rawg:game:${sourceId}`, status: 'playing', rating: null,
          addedAt: '2026-10-28T12:00:00Z' },
      }
    })]

    const requests = []
    page.on('request', request => {
      if (request.url().startsWith(artworkOrigin)) requests.push(request.url())
    })
    await page.goto('/library')
    const category = page.getByRole('group', { name: 'Library media type' }).getByRole('button', { name: filter, exact: true })
    if (filter === 'Games') await category.click()
    await expect(category).toHaveAttribute('aria-pressed', 'true')
    await expect(page.locator('.collection-card[data-type="book"]')).toHaveCount(filter === 'All' ? 1 : 0)
    const cards = page.locator('.collection-card[data-type="game"] .media-artwork')
    await expect(cards).toHaveCount(covers.length)
    const first = cards.first()
    const distant = cards.last()
    const backdrop = card => card.locator('.media-artwork__backdrop')
    const distantSource = await distant.locator('img').getAttribute('src')

    await expect(backdrop(first)).toBeAttached()
    await page.waitForLoadState('networkidle')
    const initialRequests = requests.length
    const initialCovers = new Set(requests).size
    expect(await distant.evaluate(element => element.getBoundingClientRect().top > innerHeight)).toBe(true)
    expect(requests).not.toContain(distantSource)
    expect(initialCovers).toBeLessThan(covers.length)
    await expect(backdrop(distant)).toHaveCount(0)

    await distant.scrollIntoViewIfNeeded()
    await expect(distant.locator('img')).toHaveJSProperty('naturalWidth', 800)
    await expect(distant.locator('img')).toHaveCSS('object-fit', 'contain')
    await expect(distant).toHaveCSS('aspect-ratio', '2 / 3')
    await expect(backdrop(distant)).toHaveCSS('background-image', `url("${distantSource}")`)
    expect(requests).toContain(distantSource)
    await page.waitForLoadState('networkidle')
    console.log(`${info.project.name} Library ${filter}: initial ${initialRequests} requests (${initialCovers} covers), `
      + `after scrolling ${requests.length} requests (${new Set(requests).size} covers)`)
  })
}
