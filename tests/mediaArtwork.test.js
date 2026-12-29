import assert from 'node:assert/strict'
import test from 'node:test'
import { JSDOM } from 'jsdom'
import { loadVueComponent } from './support/vueComponent.js'

test('RAWG artwork only blurs the loaded current image, including a cached image', async t => {
  const dom = new JSDOM('<!doctype html><html><body></body></html>')
  const globals = ['window', 'document', 'HTMLElement', 'SVGElement', 'Element', 'Node']
  const previous = globals.map(name => Object.getOwnPropertyDescriptor(globalThis, name))
  for (const name of globals) globalThis[name] = dom.window[name]
  t.after(() => {
    dom.window.close()
    globals.forEach((name, index) => {
      if (previous[index]) Object.defineProperty(globalThis, name, previous[index])
      else delete globalThis[name]
    })
  })

  const { mount } = await import('@vue/test-utils')
  const { nextTick } = await import('vue')
  const MediaArtwork = await loadVueComponent(new URL('../src/components/MediaArtwork.vue', import.meta.url))
  const url = name => `https://ui-fixtures.invalid/${name}.jpg`
  const artwork = name => ({ source: 'rawg', mediaType: 'game', sourceId: '51', title: 'Synthetic game', coverImage: url(name) })
  const component = mount(MediaArtwork, { props: { media: artwork('first'), linked: false } })
  const backdrop = () => component.find('.media-artwork__backdrop')
  const foreground = () => component.get('img').element
  const load = async image => {
    Object.defineProperty(image, 'naturalWidth', { configurable: true, value: 800 })
    image.dispatchEvent(new dom.window.Event('load'))
    await nextTick()
  }

  try {
    const first = foreground()
    assert.equal(backdrop().exists(), false)
    await load(first)
    assert.match(backdrop().element.style.backgroundImage, /first\.jpg/)

    await component.setProps({ media: artwork('second') })
    const second = foreground()
    assert.notEqual(first, second)
    assert.equal(backdrop().exists(), false)
    await load(first)
    assert.equal(backdrop().exists(), false)
    await load(second)
    assert.match(backdrop().element.style.backgroundImage, /second\.jpg/)

    await component.setProps({ media: artwork('first') })
    const replacement = foreground()
    await load(first)
    second.dispatchEvent(new dom.window.Event('error'))
    await nextTick()
    assert.notEqual(replacement, first)
    assert.equal(foreground(), replacement)
    assert.equal(backdrop().exists(), false)
    replacement.dispatchEvent(new dom.window.Event('error'))
    await nextTick()
    assert.match(component.text(), /No artwork/)
    assert.equal(backdrop().exists(), false)

    const prototype = dom.window.HTMLImageElement.prototype
    Object.defineProperty(prototype, 'complete', { get() { return this.getAttribute('src') === url('cached') } })
    Object.defineProperty(prototype, 'naturalWidth', { get() { return this.complete ? 800 : 0 } })
    await component.setProps({ media: artwork('cached') })
    assert.match(backdrop().element.style.backgroundImage, /cached\.jpg/)

    await component.setProps({ noReferrer: true })
    assert.equal(foreground().getAttribute('referrerpolicy'), 'no-referrer')
    assert.equal(backdrop().exists(), false)

    await component.setProps({ noReferrer: false, media: { ...artwork('unused'), source: 'igdb',
      coverImage: 'https://images.igdb.com/igdb/image/upload/t_cover_big/coFixture.jpg' } })
    await load(foreground())
    assert.equal(backdrop().exists(), false)

    await component.setProps({ media: { ...artwork('unused'), coverImage: null } })
    assert.match(component.text(), /No artwork/)
    assert.equal(component.find('img').exists(), false)
    assert.equal(backdrop().exists(), false)
  } finally {
    component.unmount()
  }
})
