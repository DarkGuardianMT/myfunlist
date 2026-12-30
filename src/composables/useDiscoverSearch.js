import { computed, onScopeDispose, ref, toValue, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuth } from './useAuth.js'
import { currentUser as sessionUser } from './authState.js'
import { openLibraryDiscoverEnabled, resolveBookProvider } from '../domain/bookProviders.js'
import { clearDiscoverSnapshots, forgetDiscoverSnapshot, getDiscoverSnapshot, rememberDiscoverSnapshot } from '../services/discoverSnapshots.js'
import { MEDIA_TYPES } from '../domain/libraryMedia.js'
import { isSupportedMediaIdentity } from '../domain/mediaIdentity.js'
import { DISCOVER_TYPES, resolveDiscoverType } from '../domain/discoverRoute.js'
import { isDiscoverSubmission } from '../router/discoverSubmission.js'
import { normalizeBookSearchOptions } from '../domain/bookSearch.js'
import { filterDiscoveryResults, normalizeResultFilters, resultFilterOptions, RESULT_FILTER_PARAMS } from '../domain/resultFilters.js'
import { discoverReturnLocation, useBrowsingReady } from '../router/browsingContext.js'
import { getGoogleBooksErrorMessage, searchBooks } from '../services/googleBooks.js'
import { ApiError, getAuthEpoch } from '../services/apiClient.js'
import { createDiscoverSearchBudget, isTmdbSearch } from '../services/discoverSearchBudget.js'
import { getOpenLibraryCooldown, openLibraryError, searchOpenLibrary } from '../services/openLibrary.js'
import {
  getIgdbErrorMessage, getRawgErrorMessage, getTmdbErrorMessage, searchGames, searchIgdbGames, searchMovies, searchTvShows,
} from '../services/mediaDiscovery.js'

export const DISCOVER_CACHE_TTL = 5 * 60 * 1000
export const DISCOVER_CACHE_LIMIT = 20
const cache = new Map()
const pending = new Map()
const queriesByType = new Map()
const PREVIEW_DELAY_MS = 450
const PREVIEW_RESULT_LIMIT = 5
let requestBudget = createDiscoverSearchBudget()
let igdbBudget = createDiscoverSearchBudget()
let cacheVersion = 0
let selectedBookProvider
const searches = { book: searchBooks, movie: searchMovies, tv: searchTvShows, game: searchGames, igdb: searchIgdbGames,
  'open-library': async (query, _, refresh) => (await searchOpenLibrary(query, {}, { refresh })).items }
const messages = { book: getGoogleBooksErrorMessage, movie: getTmdbErrorMessage, tv: getTmdbErrorMessage,
  game: getRawgErrorMessage, igdb: getIgdbErrorMessage }
const igdbSession = computed(() => {
  const account = sessionUser.value
  return `${getAuthEpoch()}:${account?.id ?? ''}:${account?.igdbPilot === true}`
})

function cancelGameRequests(type) {
  for (const [key, entry] of pending) {
    if (entry.type !== type) continue
    pending.delete(key)
    entry.controller?.abort()
  }
}

watch(igdbSession, () => {
  cancelGameRequests('igdb')
  for (const [key, entry] of cache) if (entry.type === 'igdb') cache.delete(key)
  clearDiscoverSnapshots('igdb')
  if (queriesByType.get('game')?.query.gameProvider) queriesByType.delete('game')
  if (discoverReturnLocation.value?.query?.gameProvider) discoverReturnLocation.value = location('game', '')
  igdbBudget = createDiscoverSearchBudget()
}, { flush: 'sync' })

export function clearDiscoverCache() {
  cacheVersion++
  cache.clear()
  pending.clear()
  clearDiscoverSnapshots()
  queriesByType.clear()
  selectedBookProvider = undefined
  requestBudget = createDiscoverSearchBudget()
  igdbBudget = createDiscoverSearchBudget()
}

function routeQuery(value) {
  return typeof value === 'string' && value.length <= 200 ? value.trim() : ''
}

function searchState(query = '', searchedQuery = '') {
  return { query, searchedQuery, results: [], status: searchedQuery ? 'loading' : 'idle', errorMessage: '', languageSummary: null }
}

function location(type, query, options = {}) {
  const { field, sort, language } = normalizeBookSearchOptions(options)
  return { path: '/discover', query: { type, ...(query ? { q: query } : {}),
    ...(type === 'game' && options.gameProvider === 'igdb' ? { gameProvider: 'igdb' } : {}),
    ...(type === 'all' && options.provider ? { provider: options.provider } : {}),
    ...(type === 'book' ? {
      ...(field !== 'all' ? { field } : {}),
      ...(sort !== 'relevance' ? { sort } : {}),
      ...(language !== 'any' ? { lang: language } : {}),
    } : {}),
  } }
}

function searchKey(type, query, options) {
  if (type === 'all') return JSON.stringify([type, query, options.provider])
  if (type === 'igdb') return JSON.stringify([type, query, options.accountId, options.epoch])
  if (type === 'open-library') return JSON.stringify([type, query, getAuthEpoch()])
  return JSON.stringify([type, query, ...(type === 'book' ? [options.field, options.sort, options.language] : [])])
}

function cachedSearch(key) {
  const cached = cache.get(key)
  if (!cached) return
  cache.delete(key)
  if (cached.expiresAt <= Date.now()) return
  cache.set(key, cached)
  return { results: cached.results, status: cached.results.length ? 'success' : 'empty', errorMessage: '' }
}

function search(type, query, options, { refresh = false, restoreSnapshot = !refresh, preview = false, reusePreview = false } = {}) {
  const key = searchKey(type, query, options)
  const inFlight = pending.get(key)
  if (inFlight) {
    if (!preview) inFlight.submitted = true
    return inFlight.request
  }
  // Een terugkeer herstelt ook verlopen, lege en mislukte zoekacties zonder providerverkeer.
  const previous = restoreSnapshot && getDiscoverSnapshot(type, key)
  if (previous) return Promise.resolve(previous)
  const cached = (!refresh || reusePreview) && cachedSearch(key)
  if (cached) return Promise.resolve(cached)
  const budget = type === 'igdb' ? igdbBudget : requestBudget
  if (preview && !budget.canPreview(type)) return Promise.resolve(null)
  if (type !== 'book' && type !== 'open-library') {
    const wait = budget.cooldown(type)
    if (wait) {
      const error = new ApiError(wait.error.message, wait.error.status, wait.error.code)
      error.retryAfter = wait.seconds
      return Promise.resolve({ results: [], status: 'error', errorMessage: messages[type](error) })
    }
  }
  cache.delete(key)
  const version = cacheVersion
  const controller = type === 'game' || type === 'igdb' ? new AbortController() : null
  const entry = { type, controller, submitted: !preview, request: null }
  function remember(state) {
    if (entry.submitted && version === cacheVersion && pending.get(key) === entry) rememberDiscoverSnapshot(type, key, state)
    return state
  }
  budget.start(type, preview)
  const requestOptions = controller ? { ...options, signal: controller.signal } : type === 'book' ? options : undefined
  entry.request = searches[type](query, requestOptions, refresh).then((results) => {
    const state = { results, status: results.length ? 'success' : 'empty', errorMessage: '' }
    if (version !== cacheVersion || pending.get(key) !== entry) return state
    // Open Library bewaakt zelf de houdbaarheid van de API-cache.
    if (type !== 'open-library') {
      const now = Date.now()
      for (const [key, entry] of cache) {
        if (entry.expiresAt <= now) cache.delete(key)
      }
      cache.set(key, { type, results, expiresAt: now + DISCOVER_CACHE_TTL })
      while (cache.size > DISCOVER_CACHE_LIMIT) cache.delete(cache.keys().next().value)
    }
    return remember(state)
  }).catch(error => {
    if (!controller?.signal.aborted) budget.failed(type, error, preview)
    const catalogueError = type === 'open-library' ? openLibraryError(error) : null
    return remember({ results: [], status: 'error', errorMessage: catalogueError?.message ?? messages[type](error),
      ...(catalogueError?.state === 'invalid' ? { retryable: false } : {}) })
  })
    .finally(() => {
      if (preview) budget.finishPreview()
      if (pending.get(key) === entry) pending.delete(key)
    })
  pending.set(key, entry)
  return entry.request
}

export function useDiscoverSearch({ openLibraryEnabled = openLibraryDiscoverEnabled } = {}) {
  const route = useRoute()
  const router = useRouter()
  const { currentUser, isAuthLoading, bootstrapAuth } = useAuth()
  const activeMediaType = computed(() => resolveDiscoverType(route.query))
  const canUseIgdb = computed(() => !isAuthLoading.value && currentUser.value?.igdbPilot === true)
  const gameProvider = computed(() => activeMediaType.value === 'game' && route.query.gameProvider === 'igdb' ? 'igdb' : 'rawg')
  const activeSource = computed(() => gameProvider.value === 'igdb' ? 'igdb' : activeMediaType.value)
  const igdbUnavailable = computed(() => gameProvider.value === 'igdb' && !isAuthLoading.value && !canUseIgdb.value)
  const bookProvider = computed(() => resolveBookProvider(route.query.provider, toValue(openLibraryEnabled)))
  const bookFilters = computed(() => normalizeBookSearchOptions({
    field: route.query.field, sort: route.query.sort, language: route.query.lang,
  }))
  const bookFilterAdvice = computed(() => {
    if (activeMediaType.value !== 'book') return ''
    const suggestions = []
    if (bookFilters.value.field !== 'all') suggestions.push('All fields')
    if (bookFilters.value.language !== 'any') suggestions.push('Any language')
    return suggestions.length ? `Try ${suggestions.join(' or ')} to broaden your search.` : ''
  })
  const activeSearch = ref(searchState())
  const allGroups = ref({})
  const waitingForOpenLibrary = ref(false)
  let cooldownTimer
  const resultFilters = computed(() => normalizeResultFilters(activeMediaType.value, route.query))
  const visibleResults = computed(() => filterDiscoveryResults(activeMediaType.value, activeSearch.value.results, resultFilters.value))
  const resultOptions = computed(() => resultFilterOptions(activeMediaType.value, activeSearch.value.results))
  const hasResultFilters = computed(() => Object.values(resultFilters.value).some(value => value !== 'any'))
  const drafts = new Map()
  const preview = ref(null)
  let previewTimer
  let previewVersion = 0
  const activeQuery = computed({
    get: () => activeSearch.value.query,
    set: (value) => {
      const previous = routeQuery(activeSearch.value.query)
      restoreDraft(value)
      const query = routeQuery(value)
      if (query !== previous) schedulePreview(query)
    },
  })
  let generation = 0
  let refreshLocation = null
  let clearedLocation = null

  function searchOptions(type) {
    return type === 'igdb' ? { accountId: currentUser.value?.id, epoch: getAuthEpoch() } : bookFilters.value
  }

  function restoreDraft(value) {
    activeSearch.value.query = value
    const type = activeSource.value
    drafts.set(type, { submittedQuery: activeSearch.value.searchedQuery, query: value })
    if (!value.trim()) { clearActiveSearch(); return }
    const query = routeQuery(route.query.q)
    if (type === 'all') {
      if (query) rememberDiscoverSnapshot('all', allDraftKey(query), { inputQuery: value })
      return
    }
    const saved = getDiscoverSnapshot(type, searchKey(type, query, searchOptions(type)))
    if (saved) saved.inputQuery = value
  }

  function cancelPreview() {
    clearTimeout(previewTimer)
    previewVersion++
    preview.value = null
  }

  function schedulePreview(query) {
    cancelPreview()
    const type = activeMediaType.value
    if (route.path !== '/discover' || [...query].length < 3 || query === routeQuery(route.query.q)
      || /[\u0000-\u001f\u007f]/u.test(query) || gameProvider.value === 'igdb'
      || type === 'book' && bookProvider.value === 'open-library') return
    const options = bookFilters.value
    if (type === 'all') {
      const defaults = normalizeBookSearchOptions()
      const results = MEDIA_TYPES.filter(category => category !== 'book' || bookProvider.value === 'google-books')
        .flatMap(category => cachedSearch(searchKey(category, query, defaults))?.results ?? [])
      if (results.length) showPreview(query, results)
      return
    }
    const cached = cachedSearch(searchKey(type, query, options))
    if (cached) {
      showPreview(query, cached.results)
      return
    }
    if (!isTmdbSearch(type)) return
    const version = previewVersion
    previewTimer = setTimeout(async () => {
      if (version !== previewVersion || activeSearch.value.status === 'loading') return
      const state = await search(type, query, options, { preview: true, restoreSnapshot: false })
      if (version === previewVersion && state && state.status !== 'error') showPreview(query, state.results)
    }, PREVIEW_DELAY_MS)
  }

  function showPreview(query, results) {
    preview.value = { query, results: results.filter(media => isSupportedMediaIdentity(media) && media.source !== 'igdb').slice(0, PREVIEW_RESULT_LIMIT) }
  }

  function allDraftKey(query) {
    return searchKey('all', query, { provider: bookProvider.value })
  }

  function rememberContext(query = routeQuery(route.query.q)) {
    const type = activeMediaType.value
    if (gameProvider.value === 'igdb' && !canUseIgdb.value) return
    const options = bookFilters.value
    const context = location(type, query, { ...options, provider: bookProvider.value, gameProvider: gameProvider.value })
    if (type === 'all' || type === 'book') selectedBookProvider = bookProvider.value
    if (type === 'book' && (bookProvider.value === 'open-library' || route.query.provider)) {
      context.query.provider = bookProvider.value
      if (bookProvider.value === 'open-library') {
        delete context.query.sort
        if (route.query.field === 'isbn') context.query.field = 'isbn'
        if (route.query.mode === 'strict') context.query.mode = 'strict'
      }
    }
    if (type !== 'book') {
      for (const [name, param] of Object.entries(RESULT_FILTER_PARAMS)) {
        if (resultFilters.value[name] !== 'any') context.query[param] = resultFilters.value[name]
      }
    }
    queriesByType.set(type, context)
    discoverReturnLocation.value = context
  }

  function clearActiveSearch() {
    if (route.path !== '/discover') return
    cancelPreview()
    generation++
    refreshLocation = null
    const type = activeMediaType.value
    const source = activeSource.value
    const queryValue = routeQuery(route.query.q)
    if (type === 'all') {
      forgetDiscoverSnapshot('all', allDraftKey(queryValue))
      allGroups.value = {}
      activeSearch.value.searchedQuery = ''
      activeSearch.value.status = 'idle'
    } else {
      const key = searchKey(source, queryValue, searchOptions(source))
      forgetDiscoverSnapshot(source, key)
      cache.delete(key)
      pending.get(key)?.controller?.abort()
      pending.delete(key)
    }
    drafts.delete(source)
    if (activeSearch.value.status === 'loading') activeSearch.value.status = activeSearch.value.results.length ? 'success' : 'idle'
    rememberContext('')
    if (route.query.q === undefined) return
    const query = { ...route.query }
    delete query.q
    const target = { path: '/discover', query, hash: source === 'igdb' ? '' : route.hash }
    // Alleen deze vervanging behoudt het huidige raster; een echte terugkeer wordt weer idle.
    clearedLocation = router.resolve(target).fullPath
    return router.replace(target)
  }

  function syncOpenLibraryCooldown() {
    clearTimeout(cooldownTimer)
    const cooldown = getOpenLibraryCooldown()
    waitingForOpenLibrary.value = Boolean(cooldown)
    if (cooldown) cooldownTimer = setTimeout(syncOpenLibraryCooldown, cooldown.retryAt - Date.now())
  }

  async function loadAllGroup(type, query, version, searchOptions) {
    const openLibrary = type === 'book' && bookProvider.value === 'open-library'
    allGroups.value[type] = { status: 'loading', results: [] }
    if (openLibrary && !toValue(openLibraryEnabled)) {
      allGroups.value.book = { status: 'error', results: [], retryable: false,
        errorMessage: 'Open Library discovery is currently unavailable. Choose Google Books above to search books.' }
      return
    }
    if (openLibrary && isAuthLoading.value) await bootstrapAuth()
    if (version !== generation) return
    const accountId = currentUser.value?.id ?? null
    const epoch = getAuthEpoch()
    const source = openLibrary ? 'open-library' : type
    const options = normalizeBookSearchOptions()
    const state = await search(source, query, options, searchOptions)
    if (version !== generation) return
    if (openLibrary) syncOpenLibraryCooldown()
    if (openLibrary && epoch !== getAuthEpoch()) {
      allGroups.value.book = sessionChanged()
      return
    }
    allGroups.value[type] = { ...state, ...(openLibrary ? { accountId } : {}) }
    // Een API-cachetreffer blijft ook na de TTL beschikbaar bij terugkeer.
    const key = searchKey(source, query, options)
    if (!getDiscoverSnapshot(source, key)) rememberDiscoverSnapshot(source, key, state)
  }

  function sessionChanged() {
    return { status: 'error', results: [], errorMessage: 'Search books again for your current session.' }
  }

  watch(() => currentUser.value?.id ?? null, (accountId) => {
    const group = allGroups.value.book
    if (group && Object.hasOwn(group, 'accountId') && group.accountId !== accountId) allGroups.value.book = sessionChanged()
  })

  function retryAllGroup(type) {
    const group = allGroups.value[type]
    const query = routeQuery(route.query.q)
    if (route.path !== '/discover' || activeMediaType.value !== 'all' || !query
      || !group || group.status === 'loading' || group.retryable === false) return
    if (type === 'book' && bookProvider.value === 'open-library' && getOpenLibraryCooldown()) {
      syncOpenLibraryCooldown()
      return
    }
    return loadAllGroup(type, query, generation, { refresh: true })
  }

  async function load(refresh = false, reusePreview = false) {
    cancelPreview()
    const version = ++generation
    if (route.path !== '/discover') return
    const type = activeMediaType.value
    const source = activeSource.value
    const query = routeQuery(route.query.q)
    if (type === 'book' && route.query.type !== 'book') {
      return router.replace({ path: '/discover', query: { ...route.query, type: 'book' }, hash: route.hash })
    }
    if (source !== 'igdb') rememberContext()
    const explicitSubmission = isDiscoverSubmission(router)
    if (explicitSubmission) drafts.delete(source)
    const draft = drafts.get(source)
    const input = draft?.submittedQuery === query ? draft.query : query
    activeSearch.value = searchState(input, query)
    allGroups.value = {}
    if (type === 'all') {
      if (!query) return
      if (!refresh && draft?.submittedQuery !== query) {
        activeSearch.value.query = getDiscoverSnapshot('all', allDraftKey(query))?.inputQuery ?? input
      }
      const searchOptions = { restoreSnapshot: !refresh }
      await Promise.all(MEDIA_TYPES.map(mediaType => loadAllGroup(mediaType, query, version, searchOptions)))
      if (version === generation) activeSearch.value.status = 'success'
      return
    }
    if (type === 'book' && bookProvider.value === 'open-library') { activeSearch.value.status = 'idle'; return }
    if (source === 'igdb' && isAuthLoading.value) await bootstrapAuth()
    if (version !== generation) return
    if (source === 'igdb' && !canUseIgdb.value) {
      activeSearch.value.status = 'idle'
      return
    }
    if (source === 'igdb') rememberContext()
    if (!query) return
    const options = searchOptions(source)
    try {
      const state = await search(source, query, options, { refresh, reusePreview })
      if (version !== generation || source === 'igdb' && (options.epoch !== getAuthEpoch() || !canUseIgdb.value)) return
      const { inputQuery, ...display } = state
      Object.assign(activeSearch.value, display)
      if (!explicitSubmission && draft?.submittedQuery !== query && typeof inputQuery === 'string') activeSearch.value.query = inputQuery
      // Ook een zichtbaar API-cachetreffer wordt opnieuw een begrensde terugkeersnapshot.
      rememberDiscoverSnapshot(source, searchKey(source, query, options), { ...display, inputQuery: activeSearch.value.query })
    } catch (error) {
      if (version !== generation) return
      activeSearch.value.status = 'error'
      activeSearch.value.errorMessage = messages[source](error)
    }
  }

  // Lokale resultaatfilters mogen ook na het verlopen van de cache geen zoekactie starten.
  watch([() => route.path, () => route.query.type, () => route.query.q,
    () => gameProvider.value,
    () => toValue(openLibraryEnabled),
    () => ['book', 'all'].includes(activeMediaType.value) ? route.query.provider : undefined,
    ...['field', 'sort', 'lang', 'mode'].map(name => () => activeMediaType.value === 'book' ? route.query[name] : undefined),
  ], () => {
    if (clearedLocation === route.fullPath) {
      clearedLocation = null
      rememberContext()
      return
    }
    clearedLocation = null
    const submission = refreshLocation?.fullPath === route.fullPath ? refreshLocation : null
    refreshLocation = null
    load(Boolean(submission), submission?.reusePreview)
  }, { immediate: true })
  watch(igdbSession, () => {
    drafts.delete('igdb')
    if (route.path !== '/discover' || gameProvider.value !== 'igdb' || isAuthLoading.value) return
    generation++
    cancelPreview()
    activeSearch.value = searchState()
    const target = location('game', '', { gameProvider: 'igdb' })
    const fullPath = router.resolve(target).fullPath
    if (fullPath === route.fullPath) return
    clearedLocation = fullPath
    void router.replace(target)
  }, { flush: 'sync' })
  watch(() => [route.query.resultYear, route.query.resultLanguage, route.query.resultPlatform], () => {
    if (route.path === '/discover') rememberContext()
  })
  onScopeDispose(() => { generation++; cancelPreview(); clearTimeout(cooldownTimer) })
  useBrowsingReady('/discover', computed(() => activeSearch.value.status !== 'loading'
    && !Object.values(allGroups.value).some(group => group.status === 'loading')))

  function selectMediaType(type) {
    if (type === activeMediaType.value || !DISCOVER_TYPES.includes(type)) return
    if (type === 'all') {
      const previous = queriesByType.get(type)
      const provider = selectedBookProvider ?? resolveBookProvider(undefined, toValue(openLibraryEnabled))
      return router.push(previous?.query.provider === provider ? previous : location(type, '', { provider }))
    }
    return router.push(queriesByType.get(type) || location(type, ''))
  }

  function setBookFilter(name, value) {
    if (activeMediaType.value !== 'book' || !['field', 'sort', 'language'].includes(name)) return
    const target = location('book', routeQuery(route.query.q), { ...bookFilters.value, [name]: value })
    if (route.query.provider) target.query.provider = 'google-books'
    return router.push(target)
  }

  function handleSearch() {
    const query = routeQuery(activeSearch.value.query)
    if (!query || activeSearch.value.status === 'loading' || gameProvider.value === 'igdb' && !canUseIgdb.value) return
    const type = activeMediaType.value
    if (type === 'all' && Object.values(allGroups.value).some(group => group.status === 'loading')) return
    if (query === routeQuery(route.query.q) && type === 'all') return
    const reusePreview = preview.value?.query === query
    cancelPreview()
    drafts.delete(activeSource.value)
    if (route.path === '/discover' && query === routeQuery(route.query.q)) return load(true)
    const target = location(type, query, { ...bookFilters.value, provider: bookProvider.value, gameProvider: gameProvider.value })
    if (type === 'book' && route.query.provider) target.query.provider = bookProvider.value
    const fullPath = router.resolve(target).fullPath
    if (refreshLocation?.fullPath === fullPath) return
    if (type === 'all') forgetDiscoverSnapshot('all', allDraftKey(query))
    const submission = { fullPath, reusePreview }
    refreshLocation = submission
    return router.push(target).finally(() => {
      if (refreshLocation === submission) refreshLocation = null
    })
  }

  function setBookProvider(provider) {
    if (!['open-library', 'google-books'].includes(provider) || provider === bookProvider.value) return
    if (activeMediaType.value === 'all') {
      drafts.set('all', { submittedQuery: '', query: activeSearch.value.query })
      return router.push(location('all', '', { provider }))
    }
    return router.push({ path: '/discover', query: { type: 'book', provider, ...(routeQuery(route.query.q) ? { q: routeQuery(route.query.q) } : {}) } })
  }

  function setGameProvider(provider) {
    if (activeMediaType.value !== 'game' || !['rawg', 'igdb'].includes(provider) || provider === gameProvider.value
      || provider === 'igdb' && !canUseIgdb.value) return
    const query = activeSearch.value.query
    drafts.set(provider === 'igdb' ? 'igdb' : 'game', { submittedQuery: '', query })
    generation++
    cancelPreview()
    cancelGameRequests(activeSource.value)
    activeSearch.value = searchState(query)
    return router.push(location('game', '', { gameProvider: provider }))
  }

  function setResultFilter(name, value) {
    const type = activeMediaType.value
    if (type === 'book' || !Object.hasOwn(RESULT_FILTER_PARAMS, name)) return
    const query = { ...route.query, [RESULT_FILTER_PARAMS[name]]: value }
    const normalized = normalizeResultFilters(type, query)
    for (const [key, param] of Object.entries(RESULT_FILTER_PARAMS)) {
      delete query[param]
      if (normalized[key] !== 'any') query[param] = normalized[key]
    }
    return router.push({ path: '/discover', query })
  }

  function clearResultFilters() {
    const query = { ...route.query }
    for (const param of Object.values(RESULT_FILTER_PARAMS)) delete query[param]
    return router.push({ path: '/discover', query })
  }

  return { bookProvider, setBookProvider, gameProvider, setGameProvider, canUseIgdb, igdbUnavailable,
    activeMediaType, activeSearch, activeQuery, preview, restoreDraft, allGroups, waitingForOpenLibrary, retryAllGroup,
    bookFilters, bookFilterAdvice, setBookFilter, selectMediaType, handleSearch,
    resultFilters, resultOptions, visibleResults, hasResultFilters, setResultFilter, clearResultFilters }
}
