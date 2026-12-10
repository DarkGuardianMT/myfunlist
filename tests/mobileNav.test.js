import test from 'node:test'
import assert from 'node:assert/strict'
import { createSSRApp, h } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createMemoryHistory, createRouter } from 'vue-router'
import { JSDOM } from 'jsdom'
import { createServer } from 'vite'

test('primary destinations stay fixed and Lists represents both private list types', async () => {
  const server = await createServer({ server: { middlewareMode: true, hmr: false }, appType: 'custom' })
  try {
    const { default: AppHeader } = await server.ssrLoadModule('/src/components/AppHeader.vue')
    const state = await server.ssrLoadModule('/src/composables/authState.js')
    state.isAuthLoading.value = false
    const user = { id: '1', email: 'one@example.test', displayName: null }

    async function render(path, user) {
      state.currentUser.value = user
      const routes = ['/', '/discover', '/community', '/library', '/lists', '/lists/:id', '/tier-lists',
        '/tier-lists/new', '/tier-lists/:id', '/profile', '/login', '/register', '/shared/:kind']
      const router = createRouter({ history: createMemoryHistory(), routes: routes.map(path => ({
        path, name: path === '/lists' ? 'lists' : undefined,
        meta: { listsSection: /^\/(?:tier-)?lists(?:\/|$)/.test(path) },
        component: { render: () => null },
      })) })
      await router.push(path)
      const app = createSSRApp({ render: () => h(AppHeader) })
      app.use(router)
      return new JSDOM(await renderToString(app)).window.document
    }

    const anonymous = await render('/login', null)
    const desktop = anonymous.querySelector('nav[aria-label="Main navigation"]')
    const mobile = anonymous.querySelector('nav[aria-label="Mobile navigation"]')
    const labels = nav => [...nav.querySelectorAll('a')].map(link => link.textContent.trim())
    assert.deepEqual(labels(desktop), ['Discover', 'Library', 'Lists', 'Community'])
    assert.deepEqual(labels(mobile), ['Home', 'Discover', 'Library', 'Lists', 'Community'])
    assert.equal(mobile.querySelectorAll('svg[aria-hidden="true"]').length, 5)
    assert.equal(anonymous.querySelector('.brand').getAttribute('href'), '/')
    assert.deepEqual(labels(anonymous.querySelector('.guest-actions')), ['Login', 'Register'])
    assert.deepEqual(labels(anonymous.querySelector('.account-menu')), ['Login', 'Create an account'])

    const profile = await render('/profile', user)
    assert.deepEqual(labels(profile.querySelector('.mobile-nav')), labels(mobile))
    assert.equal(profile.querySelector('.mobile-nav [aria-current]'), null)
    assert.equal(profile.querySelector('.site-nav [aria-current]'), null)
    assert.deepEqual(labels(profile.querySelector('.account-menu')), ['Account settings'])
    assert.ok(profile.querySelector('.account-menu button'))

    const pages = [
      ['/discover', 'Discover', 'page'], ['/library', 'Library', 'page'], ['/community', 'Community', 'page'],
      ['/lists', 'Lists', 'page'], ['/lists/123', 'Lists', 'location'], ['/tier-lists', 'Lists', 'location'],
      ['/tier-lists/new', 'Lists', 'location'], ['/tier-lists/123', 'Lists', 'location'],
    ]
    for (const [path, label, current] of pages) {
      const page = await render(path, user)
      for (const nav of page.querySelectorAll('nav')) {
        const links = [...nav.querySelectorAll('[aria-current]')]
        assert.deepEqual(links.map(link => [link.textContent.trim(), link.getAttribute('aria-current')]), [[label, current]])
      }
    }
    const home = await render('/', null)
    assert.equal(home.querySelector('.mobile-nav [aria-current="page"]').textContent.trim(), 'Home')
    const shared = await render('/shared/tier-lists', null)
    assert.equal(shared.querySelector('nav [aria-current]'), null)
  } finally {
    await server.close()
  }
})
