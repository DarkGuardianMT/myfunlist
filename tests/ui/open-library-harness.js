// Alleen de geïsoleerde componenttest gebruikt deze prop; de bouwschakelaar blijft false.
history.replaceState(null, '', `/discover${location.search}`)
const { default: router } = await import('../../src/router/index.js')
router.getRoutes().find(route => route.name === 'discover').meta.openLibraryEnabled = true
await import('../../src/main.js')
