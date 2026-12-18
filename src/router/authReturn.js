import { computed, onScopeDispose } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { resolveBookProvider } from '../domain/bookProviders.js'
import { normalizeBookSearchOptions } from '../domain/bookSearch.js'
import { resolveDiscoverType } from '../domain/discoverRoute.js'
import { MEDIA_TYPES } from '../domain/libraryMedia.js'
import { isSupportedMediaIdentity } from '../domain/mediaIdentity.js'
import { normalizeResultFilters, RESULT_FILTER_PARAMS } from '../domain/resultFilters.js'
import { normalizeOpenLibraryOptions } from '../services/openLibrary.js'

const controls = /[\u0000-\u001f\u007f]/
const discoverSources = { book: 'google-books', movie: 'tmdb', tv: 'tmdb', game: 'rawg' }

export function discoverResultId(media, workId) {
  if (!isSupportedMediaIdentity(media)) return undefined
  if (media.source === 'open-library' && !/^OL[1-9][0-9]{0,28}W$/.test(workId ?? '')) return undefined
  return media.source === 'open-library'
    ? `result-${workId}.${media.sourceId}`
    : `result-${media.sourceId}`
}

export function cinemaReturnMovie(route) {
  if (route.path !== '/discover' || route.query.q || resolveDiscoverType(route.query) !== 'movie') return null
  const [, sourceId] = /^#result-([1-9][0-9]{0,19})$/.exec(route.hash) || []
  return sourceId ? { source: 'tmdb', mediaType: 'movie', sourceId } : null
}

function discoverOptions(mediaType, query, bookProvider) {
  if (mediaType === 'book') {
    const filters = { field: query.field, language: query.lang, sort: query.sort, languageMode: query.mode }
    const options = bookProvider === 'open-library' ? normalizeOpenLibraryOptions(filters) : normalizeBookSearchOptions(filters)
    return { provider: bookProvider, field: options.field, lang: options.language,
      sort: options.sort, mode: options.languageMode }
  }
  const filters = normalizeResultFilters(mediaType, query)
  return Object.fromEntries(Object.entries(RESULT_FILTER_PARAMS)
    .filter(([name]) => filters[name] !== 'any').map(([name, key]) => [key, filters[name]]))
}

function discoverReturn(query, hash, openLibraryEnabled) {
  const { type, q, provider } = query
  if (type !== undefined && !MEDIA_TYPES.includes(type) || q !== undefined && (!q.trim() || q.length > 200)) return null
  const mediaType = resolveDiscoverType(query)
  const bookProvider = resolveBookProvider(provider, openLibraryEnabled)
  if (mediaType === 'book' && (provider !== undefined && provider !== bookProvider
    || bookProvider === 'open-library' && !openLibraryEnabled)) return null
  const validOptions = discoverOptions(mediaType, query, bookProvider)
  if (!Object.entries(query).every(([key, value]) => key === 'type' || key === 'q'
    || Object.hasOwn(validOptions, key) && validOptions[key] === value)) return null

  if (hash) {
    const openLibrary = validOptions.provider === 'open-library'
    const match = openLibrary ? /^#result-(OL\d+W)\.(OL\d+M)$/.exec(hash) : /^#result-([A-Za-z0-9_-]+)$/.exec(hash)
    if (!match) return null
    const source = validOptions.provider || discoverSources[mediaType]
    const id = discoverResultId({ source, mediaType, sourceId: openLibrary ? match[2] : match[1] }, match[1])
    if (!id || hash !== `#${id}`) return null
  }
  return { path: '/discover', query, hash }
}

export function validateAuthReturn(value, { openLibraryEnabled = false, tierListsEnabled = false } = {}) {
  if (typeof value !== 'string' || value.length > 5000 || controls.test(value)) return null
  // Vergelijk het ruwe pad voor normalisatie. Alleen bekende paden en expliciete parameters zijn toegestaan.
  const [, path, search, hash = ''] = /^([^?#]+)(?:\?([^#]*))?(#.*)?$/u.exec(value) || []
  if (!path) return null
  const entries = []
  if (search !== undefined) {
    try { decodeURIComponent(search) } catch { return null }
    entries.push(...new URLSearchParams(search))
    if (search.startsWith('?') || entries.length === 0 || entries.some(([key, item]) => controls.test(key) || controls.test(item))
      || new Set(entries.map(([key]) => key)).size !== entries.length) return null
  }
  const query = Object.fromEntries(entries)
  if (path === '/discover') return discoverReturn(query, hash, openLibraryEnabled)
  if (hash) return null
  if (path === '/lists' && entries.length === 1 && query.create === '1') return { path, query }
  if (entries.length) return null
  if (path === '/library' || path === '/lists'
    || tierListsEnabled && (path === '/tier-lists' || path === '/tier-lists/new')) return { path }
  const [, mediaType, source, sourceId] = /^\/media\/([^/]+)\/([^/]+)\/([^/]+)$/.exec(path) || []
  return isSupportedMediaIdentity({ mediaType, source, sourceId }) ? { path } : null
}

export function authLocation(path, returnTo) {
  return returnTo ? { path, query: { returnTo } } : { path }
}

export function discoverAuthLocation(router, media, displayedQuery, workId) {
  const resultId = discoverResultId(media, workId)
  if (!resultId) return undefined
  const current = router.currentRoute.value.query
  const query = { type: media.mediaType, q: displayedQuery || undefined }
  for (const [key, value] of Object.entries(discoverOptions(media.mediaType, current, media.source))) {
    if (key === 'provider' || current[key] !== undefined) query[key] = value
  }
  const returnTo = router.resolve({ path: '/discover', query, hash: `#${resultId}` }).fullPath
  return authLocation('/login', returnTo)
}

export function useAuthReturn() {
  const route = useRoute()
  const router = useRouter()
  const target = computed(() => validateAuthReturn(route.query.returnTo, {
    openLibraryEnabled: router.resolve('/discover').meta.openLibraryEnabled,
    tierListsEnabled: router.hasRoute('tier-lists-create'),
  }))
  const destination = computed(() => target.value || { path: '/library' })
  let active = true
  onScopeDispose(() => { active = false })

  return {
    destination,
    hasReturn: computed(() => Boolean(target.value)),
    switchTo: path => authLocation(path, target.value && router.resolve(target.value).fullPath),
    async authenticate(action, email, password) {
      const location = route.fullPath
      const next = destination.value
      const user = await action(email, password)
      if (user && active && route.fullPath === location) await router.replace(next)
    },
  }
}
