<script setup>
import { getAuthEpoch, resourceErrorMessage } from '../services/apiClient.js'
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import OpenLibraryDiscover from '../components/OpenLibraryDiscover.vue'
import OpenLibraryWorkCard from '../components/OpenLibraryWorkCard.vue'
import BookCard from '../components/BookCard.vue'
import GameCard from '../components/GameCard.vue'
import GameDuplicatePrompt from '../components/GameDuplicatePrompt.vue'
import IgdbAttribution from '../components/IgdbAttribution.vue'
import LibraryAddButton from '../components/LibraryAddButton.vue'
import MovieCard from '../components/MovieCard.vue'
import CinemaCollectionHeading from '../components/CinemaCollectionHeading.vue'
import RawgAttribution from '../components/RawgAttribution.vue'
import TmdbAttribution from '../components/TmdbAttribution.vue'
import TvCard from '../components/TvCard.vue'
import MediaTypeIcon from '../components/MediaTypeIcon.vue'
import MediaTypeSelector from '../components/MediaTypeSelector.vue'
import { orderMediaCategories } from '../domain/mediaPresentation.js'
import { resultLanguageLabel } from '../domain/resultFilters.js'
import { useLibrary } from '../composables/useLibrary.js'
import { useAuth } from '../composables/useAuth.js'
import { useDiscoverSearch } from '../composables/useDiscoverSearch.js'
import { useNetherlandsCinema } from '../composables/useNetherlandsCinema.js'
import { openLibraryDiscoverEnabled } from '../domain/bookProviders.js'
import { getMediaDetailRoute } from '../domain/mediaIdentity.js'
import { possibleGameMatches } from '../domain/gameDuplicates.js'
import { getDiscoverSnapshot, rememberDiscoverSnapshot, forgetDiscoverSnapshot } from '../services/discoverSnapshots.js'
import { cinemaReturnMovie, discoverAuthLocation, discoverResultId } from '../router/authReturn.js'
import { useBrowsingReady } from '../router/browsingContext.js'

const props = defineProps({ openLibraryEnabled: { type: Boolean, default: openLibraryDiscoverEnabled } })
const router = useRouter()
const route = useRoute()

const discoveryTypes = orderMediaCategories([
  {
    id: 'book',
    label: 'Books',
    heading: 'Discover books',
    intro: 'A familiar favourite. An unexpected find. Your next chapter starts here.',
    searchTitle: 'Search books',
    searchLabel: 'Title, author, or ISBN',
    placeholder: 'For example: The Hobbit',
    idleMessage: 'Enter a title, author, or ISBN to find books.',
    provider: 'Google Books',
    singular: 'book',
    plural: 'books',
  },
  {
    id: 'movie',
    label: 'Movies',
    heading: 'Discover movies',
    intro: 'For the big screen, the quiet evening, and everything that stays with you.',
    searchTitle: 'Search movies',
    searchLabel: 'Movie title',
    placeholder: 'For example: Inception',
    idleMessage: 'Enter a title to find movies.',
    provider: 'TMDB',
    singular: 'movie',
    plural: 'movies',
  },
  {
    id: 'tv',
    label: 'TV Shows',
    heading: 'Discover TV shows',
    intro: 'One episode becomes a whole new world. Find your next great series.',
    searchTitle: 'Search TV shows',
    searchLabel: 'TV show title',
    placeholder: 'For example: Breaking Bad',
    idleMessage: 'Enter a title to find TV shows.',
    provider: 'TMDB',
    singular: 'TV show',
    plural: 'TV shows',
  },
  {
    id: 'game',
    label: 'Games',
    heading: 'Discover games',
    intro: 'New worlds. Different rules. Find your next adventure.',
    searchTitle: 'Search games',
    searchLabel: 'Game title',
    placeholder: 'For example: Stardew Valley',
    idleMessage: 'Enter a title to find games.',
    provider: 'RAWG',
    singular: 'game',
    plural: 'games',
  },
])

const { bookProvider, setBookProvider, gameProvider, setGameProvider, canUseIgdb, igdbUnavailable,
  activeMediaType, activeSearch, activeQuery, preview, restoreDraft, allGroups, waitingForOpenLibrary,
  retryAllGroup, bookFilters, bookFilterAdvice,
  setBookFilter, selectMediaType, handleSearch: submitSearch, resultFilters, resultOptions, visibleResults, hasResultFilters, setResultFilter, clearResultFilters } = useDiscoverSearch({ openLibraryEnabled: () => props.openLibraryEnabled })
const idleMovies = computed(() => route.path === '/discover' && activeMediaType.value === 'movie'
  && activeSearch.value.status === 'idle' && !activeSearch.value.searchedQuery && !route.query.q)
const { collection, loading: cinemaLoading } = useNetherlandsCinema(idleMovies)
const cinema = computed(() => idleMovies.value ? collection.value : null)
const missingCinemaMovie = computed(() => {
  if (!idleMovies.value || cinemaLoading.value) return null
  const movie = cinemaReturnMovie(route)
  return movie && !cinema.value?.items.some(item => item.sourceId === movie.sourceId) ? movie : null
})
useBrowsingReady('/discover', computed(() => !idleMovies.value || !cinemaLoading.value))
watch(missingCinemaMovie, (movie) => {
  if (!movie) return
  const heading = document.getElementById('cinema-list-title')
  heading?.focus()
}, { flush: 'post' })
watch(cinema, (list) => {
  const draft = getDiscoverSnapshot('nl-cinema', 'idle')?.inputQuery
  if (list && !activeQuery.value && draft) restoreDraft(draft)
})
watch(activeQuery, (query) => {
  if (cinema.value) rememberDiscoverSnapshot('nl-cinema', 'idle', { inputQuery: query })
})

function handleSearch() {
  if (cinema.value && activeQuery.value.trim()) forgetDiscoverSnapshot('nl-cinema', 'idle')
  return submitSearch()
}
const bookSearchLabel = computed(() => ({ all: 'Title, author, or ISBN', title: 'Book title', author: 'Author name' })[bookFilters.value.field])
const bookLanguageLabel = computed(() => ({ en: 'English', nl: 'Dutch', tr: 'Turkish' })[bookFilters.value.language])
const resultPresentation = {
  book: { component: BookCard, prop: 'book', grid: 'book-grid', label: 'Book search results' },
  movie: { component: MovieCard, prop: 'movie', grid: 'media-grid', label: 'Movie search results' },
  tv: { component: TvCard, prop: 'show', grid: 'media-grid', label: 'TV show search results' },
  game: { component: GameCard, prop: 'game', grid: 'game-grid', label: 'Game search results' },
}
const allType = {
  id: 'all', heading: 'Discover all media', searchTitle: 'Search all media',
  searchLabel: 'Title, author, or ISBN', placeholder: 'For example: The Hobbit',
  idleMessage: 'Enter a search to find movies, TV shows, books, and games.',
}
const isAll = computed(() => activeMediaType.value === 'all')
const activeType = computed(() => isAll.value ? allType : discoveryTypes.find(type => type.id === activeMediaType.value))
const activeProviderLabel = computed(() => gameProvider.value === 'igdb' ? 'IGDB' : activeType.value.provider)
const previewSources = computed(() => new Set(preview.value?.results.map(media => media.source)))
const previewTypeLabels = Object.fromEntries(discoveryTypes.map(type => [type.id, type.singular]))
const isSearching = computed(() => activeSearch.value.status === 'loading'
  || Object.values(allGroups.value).some(group => group.status === 'loading'))
const displayGroups = computed(() => {
  if (isAll.value) return discoveryTypes.filter(type => allGroups.value[type.id]).map(type => ({
    type, ...allGroups.value[type.id],
    openLibrary: type.id === 'book' && bookProvider.value === 'open-library',
  }))
  if (cinema.value || activeSearch.value.status === 'success') {
    return [{ type: activeType.value, results: cinema.value?.items ?? visibleResults.value }]
  }
  return []
})
const addingMediaKeys = ref(new Set())
const duplicate = ref(null)
const libraryFeedback = ref('')
const libraryFeedbackType = ref('status')
const { currentUser, isAuthLoading } = useAuth()
const {
  isLibraryLoaded,
  displayLibraryItems,
  libraryError,
  loadLibrary,
  getMediaKey,
  hasLibraryItem,
  addLibraryItem,
} = useLibrary()

async function loadActiveLibrary() {
  if (!currentUser.value || isAuthLoading.value) return
  if (activeMediaType.value === 'book' && bookProvider.value === 'open-library') return
  await retryLibrary()
}

async function retryLibrary() {
  try { await loadLibrary() } catch { /* De gedeelde foutstatus toont de oorzaak. */ }
}

watch([currentUser, isAuthLoading], async () => {
  libraryFeedback.value = ''
  duplicate.value = null
  addingMediaKeys.value = new Set()
  await loadActiveLibrary()
}, { immediate: true })
watch([activeMediaType, bookProvider], loadActiveLibrary)

watch([() => route.fullPath, activeSearch], () => { libraryFeedback.value = ''; duplicate.value = null }, { flush: 'sync' })

async function handleAddToLibrary(media, confirmed = false) {
  if (!currentUser.value) return
  const mediaKey = getMediaKey(media)

  if (!isLibraryLoaded.value || libraryError.value || !mediaKey || hasLibraryItem(media) || addingMediaKeys.value.has(mediaKey)
    || media.source === 'igdb' && (!canUseIgdb.value || gameProvider.value !== 'igdb')) {
    return
  }

  if (!confirmed) {
    const matches = possibleGameMatches(media, displayLibraryItems.value)
    if (matches.length) {
      duplicate.value = { media, mediaKey, matches, epoch: getAuthEpoch() }
      return
    }
  }
  duplicate.value = null

  addingMediaKeys.value.add(mediaKey)
  const epoch = getAuthEpoch()
  const search = activeSearch.value
  const path = route.fullPath
  const canSend = () => epoch === getAuthEpoch()
    && (media.source !== 'igdb' || canUseIgdb.value)
  const showFeedback = () => canSend() && search === activeSearch.value && path === route.fullPath
  libraryFeedback.value = ''

  try {
    const result = await addLibraryItem(media, canSend)
    if (!showFeedback()) return
    libraryFeedbackType.value = 'status'
    libraryFeedback.value = result.added
      ? `“${media.title}” was added to your Library.`
      : `“${media.title}” is already in your Library.`
  } catch (error) {
    if (!showFeedback()) return
    libraryFeedbackType.value = 'alert'
    libraryFeedback.value = resourceErrorMessage(error, 'This item could not be added. Please try again.')
  } finally {
    if (epoch === getAuthEpoch()) addingMediaKeys.value.delete(mediaKey)
  }
}

function confirmDuplicate() {
  const pending = duplicate.value
  if (pending?.epoch === getAuthEpoch()) return handleAddToLibrary(pending.media, true)
}

function isAdding(media) {
  const mediaKey = getMediaKey(media)

  return Boolean(mediaKey && addingMediaKeys.value.has(mediaKey))
}

function cardProps(media, type) {
  return { [resultPresentation[type].prop]: media, poster: true,
    ...(cinema.value ? { rank: media.rank } : {}),
    ...(type === 'book' ? { compactMetadata: true, showProviderLink: true } : {}) }
}

function editionLogin(work) {
  return discoverAuthLocation(router, {
    mediaType: 'book', source: 'open-library', sourceId: work.selectedEdition?.editionId,
  }, activeSearch.value.searchedQuery, work.workId)
}
</script>

<template>
  <div class="discover-page" :class="{ 'discover-page--books': activeMediaType === 'book' }">
    <section class="page-intro" aria-labelledby="page-title">
      <p class="discover-eyebrow cinematic-eyebrow">Make room for a new favourite</p>
      <h1 id="page-title">{{ activeType.heading }}</h1>
      <p v-if="activeType.intro">{{ activeType.intro }}</p>
    </section>

    <div class="discover-toolbar">
      <MediaTypeSelector :model-value="activeMediaType" label="Choose a discovery type" include-all @update:model-value="selectMediaType" />

      <div v-if="activeMediaType === 'book' || isAll" class="book-provider-choice">
        <label for="book-provider">Book catalogue</label>
        <select id="book-provider" :value="bookProvider" @change="setBookProvider($event.target.value)">
          <option value="google-books">Google Books</option>
          <option value="open-library">Open Library</option>
        </select>
      </div>
      <div v-else-if="activeMediaType === 'game' && canUseIgdb" class="book-provider-choice">
        <label for="game-provider">Games catalogue</label>
        <select id="game-provider" :value="gameProvider" @change="setGameProvider($event.target.value)">
          <option value="rawg">RAWG</option>
          <option value="igdb">IGDB</option>
        </select>
      </div>
    </div>
    <OpenLibraryDiscover v-if="activeMediaType === 'book' && bookProvider === 'open-library'" :enabled="openLibraryEnabled" />
    <section v-else class="discovery-search" :class="{ 'book-discovery': activeMediaType === 'book', 'all-discovery': isAll }" :aria-labelledby="`${activeMediaType}-search-title`">
      <div class="discovery-search-panel" :class="{ 'book-search-panel': activeMediaType === 'book' }">
        <div class="discovery-search-heading">
          <h2 :id="`${activeMediaType}-search-title`">{{ activeType.searchTitle }}</h2>

          <p v-if="activeMediaType === 'book'" class="google-attribution"><a href="https://books.google.com" target="_blank" rel="noopener noreferrer"><img src="https://books.google.com/googlebooks/images/poweredby.png" alt="Powered by Google" /></a></p>
          <span v-else-if="activeProviderLabel" class="catalogue-badge">{{ activeProviderLabel }}</span>
        </div>
        <form class="discovery-search__form" role="search" @submit.prevent="handleSearch">
          <label :for="`${activeMediaType}-query`">{{ activeMediaType === 'book' ? bookSearchLabel : activeType.searchLabel }}</label>
          <div class="discovery-search__controls">
            <input
              :id="`${activeMediaType}-query`"
              v-model="activeQuery"
              type="search"
              :name="`${activeMediaType}-query`"
              :placeholder="activeMediaType === 'book' && bookFilters.field === 'author' ? 'For example: Ursula Le Guin' : activeType.placeholder"
              maxlength="200"
              autocomplete="off"
            />
            <button
              type="submit"
              :disabled="isSearching || igdbUnavailable || !activeSearch.query.trim() || isAll && activeSearch.query.trim() === activeSearch.searchedQuery"
            >
              {{ activeSearch.status === 'loading' ? 'Searching…' : 'Search' }}
            </button>
          </div>
          <div v-if="activeMediaType === 'book'" class="book-search-filters">
            <div>
              <label for="book-search-field">Search in</label>
              <select id="book-search-field" :value="bookFilters.field" @change="setBookFilter('field', $event.target.value)">
                <option value="all">All fields</option>
                <option value="title">Title</option>
                <option value="author">Author</option>
              </select>
            </div>
            <div>
              <label for="book-search-language">Language</label>
              <select id="book-search-language" :value="bookFilters.language" @change="setBookFilter('language', $event.target.value)">
                <option value="any">Any language</option>
                <option value="en">English</option>
                <option value="nl">Dutch</option>
                <option value="tr">Turkish</option>
              </select>
            </div>
          </div>
          <div class="search-preview" aria-live="polite" aria-atomic="true">
            <p v-if="preview" id="search-preview-label">
              {{ preview.results.length ? 'Preview' : 'No preview matches' }} for “{{ preview.query }}”
            </p>
          </div>
          <ul v-if="preview?.results.length" class="search-preview-list" aria-labelledby="search-preview-label">
            <li v-for="media in preview.results" :key="getMediaKey(media)">
              <RouterLink class="inline-link" :to="getMediaDetailRoute(media)">{{ media.title }}</RouterLink>
              <span v-if="isAll || media.releaseYear || media.firstAirYear || media.publishedYear">
                {{ [isAll ? previewTypeLabels[media.mediaType] : null, media.releaseYear || media.firstAirYear || media.publishedYear].filter(Boolean).join(' · ') }}
              </span>
            </li>
          </ul>
          <p v-if="isAll && !allGroups.book && previewSources.has('google-books')" class="google-attribution search-preview">
            <a href="https://books.google.com" target="_blank" rel="noopener noreferrer"><img src="https://books.google.com/googlebooks/images/poweredby.png" alt="Powered by Google" /></a>
          </p>
        </form>
        <div v-if="!isAll && activeMediaType !== 'book' && !cinema" class="returned-result-filters">
          <div class="result-filter-heading"><span>Filter returned results</span><button v-if="hasResultFilters" type="button" class="text-button" @click="clearResultFilters">Clear result filters</button></div>
          <div class="book-search-filters">
            <div>
              <label :for="`${activeMediaType}-result-year`">{{ activeMediaType === 'tv' ? 'First aired' : 'Release year' }}</label>
              <select :id="`${activeMediaType}-result-year`" :value="resultFilters.year" @change="setResultFilter('year', $event.target.value)">
                <option value="any">Any year</option>
                <option v-if="resultFilters.year !== 'any' && !resultOptions.years.includes(resultFilters.year)" :value="resultFilters.year">{{ resultFilters.year === 'unknown' ? 'Not supplied' : resultFilters.year }} (selected)</option>
                <option v-for="value in resultOptions.years" :key="value" :value="value">{{ value === 'unknown' ? 'Not supplied' : value }}</option>
              </select>
            </div>
            <div v-if="activeMediaType === 'game'">
              <label for="game-result-platform">Platform</label>
              <select id="game-result-platform" :value="resultFilters.platform" @change="setResultFilter('platform', $event.target.value)">
                <option value="any">Any platform</option>
                <option v-if="resultFilters.platform !== 'any' && !resultOptions.platforms.includes(resultFilters.platform)" :value="resultFilters.platform">{{ resultFilters.platform === 'unknown' ? 'Not supplied' : resultFilters.platform }} (selected)</option>
                <option v-for="value in resultOptions.platforms" :key="value" :value="value">{{ value === 'unknown' ? 'Not supplied' : value }}</option>
              </select>
            </div>
            <div v-else>
              <label :for="`${activeMediaType}-result-language`">Original language</label>
              <select :id="`${activeMediaType}-result-language`" :value="resultFilters.language" @change="setResultFilter('language', $event.target.value)">
                <option value="any">Any language</option>
                <option v-if="resultFilters.language !== 'any' && !resultOptions.languages.includes(resultFilters.language)" :value="resultFilters.language">{{ resultLanguageLabel(resultFilters.language) }} (selected)</option>
                <option v-for="value in resultOptions.languages" :key="value" :value="value">{{ resultLanguageLabel(value) }}</option>
              </select>
            </div>
          </div>
          <p>Filters apply only to this search's returned results (up to 20), keeping provider order. They do not send another search. A new search query clears them.</p>
        </div>
      </div>

      <CinemaCollectionHeading v-if="cinema || missingCinemaMovie" :collection="cinema" />
      <p v-if="missingCinemaMovie" class="catalogue-state">
        {{ cinema ? 'This film is no longer in the list.' : 'The cinema list is unavailable.' }}
        <RouterLink class="inline-link" :to="getMediaDetailRoute(missingCinemaMovie)">Open film details</RouterLink>
      </p>
      <div v-if="!isAll && activeSearch.status === 'idle' && !cinema && !missingCinemaMovie" class="discovery-welcome" aria-hidden="true"><MediaTypeIcon :type="activeMediaType" /><span>A little curiosity.<br /><strong>A whole new world.</strong></span></div>

      <div v-if="isAll" class="catalogue-summary" aria-live="polite">
        <p>{{ activeSearch.searchedQuery ? `Results for “${activeSearch.searchedQuery}”` : activeType.idleMessage }}</p>
      </div>
      <div v-else-if="!cinema && !missingCinemaMovie" class="discovery-search__feedback catalogue-summary" :class="{ 'catalogue-state': activeSearch.status !== 'success', 'catalogue-state--error': activeSearch.status === 'error' }" aria-live="polite" aria-atomic="true">
        <span v-if="activeSearch.status === 'success'" class="result-source">{{ activeProviderLabel }} search results</span>
        <p v-if="igdbUnavailable">IGDB is unavailable for this session.</p>
        <p v-else-if="activeSearch.status === 'idle'">{{ activeType.idleMessage }}</p>
        <p v-else-if="activeSearch.status === 'loading'" role="status">
          Searching {{ activeProviderLabel }} for “{{ activeSearch.searchedQuery }}”…
        </p>
        <p v-else-if="activeSearch.status === 'empty'">
          No {{ activeType.plural }} found for “{{ activeSearch.searchedQuery }}”. Try a different
          search.<template v-if="bookFilterAdvice"> {{ bookFilterAdvice }}</template>
        </p>
        <p v-else-if="activeSearch.status === 'error'" class="discovery-search__error" role="alert">
          {{ activeSearch.errorMessage }}
        </p>
        <p v-else>
          <template v-if="activeMediaType !== 'book' && hasResultFilters">Showing {{ visibleResults.length }} of </template>{{ activeSearch.results.length }}
          {{ activeSearch.results.length === 1 ? activeType.singular : activeType.plural }} found for
          “{{ activeSearch.searchedQuery }}”.
        </p>
        <p v-if="activeMediaType === 'book' && bookLanguageLabel" class="book-language-notice">
          Requested {{ bookLanguageLabel }} from Google Books. Its language restriction can be unreliable; all returned results remain visible in provider order. Check each book's metadata.
        </p>
      </div>

      <div v-if="!isAll && activeSearch.status === 'loading'" class="catalogue-skeletons" aria-hidden="true">
        <div v-for="index in 4" :key="index" class="catalogue-skeleton"><span /><div><i /><i /><i /></div></div>
      </div>

      <p
        v-if="libraryFeedback"
        class="library-feedback"
        :class="{ 'library-feedback--error': libraryFeedbackType === 'alert' }"
        :role="libraryFeedbackType"
      >
        {{ libraryFeedback }}
        <RouterLink
          v-if="libraryFeedbackType === 'status'"
          class="inline-link"
          to="/library"
        >
          View Library
        </RouterLink>
      </p>

      <p v-if="currentUser && libraryError" class="library-feedback library-feedback--error" role="alert">
        Your Library could not be loaded.
        <button class="text-button" type="button" @click="retryLibrary">Try again</button>
      </p>

      <button v-if="activeSearch.status === 'error'" class="catalogue-retry" type="button" @click="handleSearch">Retry search</button>
      <button v-if="gameProvider === 'igdb' && (igdbUnavailable || ['empty', 'error'].includes(activeSearch.status))"
        class="catalogue-retry" type="button" @click="setGameProvider('rawg')">Switch to RAWG</button>
      <div v-if="!isAll && activeSearch.status === 'success' && !visibleResults.length" class="catalogue-state" role="status"><p>No returned results match these filters. Clear them or try a different search.</p><button class="text-button" type="button" @click="clearResultFilters">Show all returned results</button></div>
      <component
        :is="isAll ? 'section' : 'div'"
        v-for="group in displayGroups"
        :key="group.type.id"
        :class="{ 'all-discovery-group': isAll }"
        :aria-labelledby="isAll ? `all-results-${group.type.id}` : undefined"
      >
        <template v-if="isAll">
          <h3 :id="`all-results-${group.type.id}`">{{ group.type.label }}</h3>
          <div class="all-group-feedback" aria-live="polite" aria-atomic="true">
            <p v-if="group.status === 'loading'">Searching…</p>
            <p v-else-if="group.status === 'empty'">No {{ group.type.plural }} found.</p>
            <p v-else-if="group.status === 'error'" class="discovery-search__error">{{ group.errorMessage }}</p>
            <p v-else>{{ group.results.length }} {{ group.openLibrary ? (group.results.length === 1 ? 'Work' : 'Works') : (group.results.length === 1 ? group.type.singular : group.type.plural) }} found.</p>
          </div>
          <button v-if="group.status === 'error' && group.retryable !== false" class="catalogue-retry" type="button"
            :disabled="group.openLibrary && waitingForOpenLibrary" @click="retryAllGroup(group.type.id)">
            {{ group.openLibrary && waitingForOpenLibrary ? 'Wait before retrying Books' : `Retry ${group.type.label}` }}
          </button>
        </template>
        <template v-if="group.openLibrary">
          <div v-if="group.results.length" class="open-library-results" aria-label="Open Library Work search results">
            <OpenLibraryWorkCard v-for="work in group.results" :key="work.workId" :work="work" all-results
              :login-location="editionLogin(work)" :can-renew="!waitingForOpenLibrary" @renew-search="retryAllGroup('book')" />
          </div>
          <p class="catalogue-attribution">Book metadata and covers: <a href="https://openlibrary.org" target="_blank" rel="noopener noreferrer">Open Library</a>.</p>
        </template>
        <component
          :is="cinema ? 'ol' : 'div'"
          v-else-if="group.results.length || !isAll"
          :class="[resultPresentation[group.type.id].grid, { 'cinema-grid': cinema }]"
          :role="cinema ? 'list' : undefined"
          :aria-labelledby="cinema ? 'cinema-list-title' : undefined"
          :aria-label="cinema ? undefined : resultPresentation[group.type.id].label"
        >
          <component
            :is="resultPresentation[group.type.id].component"
            v-for="(media, index) in group.results"
            :key="getMediaKey(media) || index"
            :id="discoverResultId(media, undefined, isAll)"
            tabindex="-1"
            v-bind="cardProps(media, group.type.id)"
          >
            <RouterLink
              v-if="!currentUser && !isAuthLoading && discoverResultId(media)"
              class="library-add-button"
              :to="discoverAuthLocation(router, media, activeSearch.searchedQuery)"
              :aria-label="`Log in to add: ${media.title}`"
            >Log in to add</RouterLink>
            <GameDuplicatePrompt v-else-if="duplicate?.mediaKey === getMediaKey(media)" :matches="duplicate.matches"
              @confirm="confirmDuplicate" @cancel="duplicate = null" />
            <LibraryAddButton
              v-else
              :media="media"
              :is-library-loaded="isLibraryLoaded"
              :is-anonymous="!currentUser && !isAuthLoading"
              :has-load-error="Boolean(libraryError)"
              :is-added="hasLibraryItem(media)"
              :is-adding="isAdding(media)"
              :has-identity="Boolean(discoverResultId(media))"
              @add="handleAddToLibrary"
            />
          </component>
        </component>
        <p v-if="isAll && group.type.id === 'book' && !group.openLibrary" class="google-attribution"><a href="https://books.google.com" target="_blank" rel="noopener noreferrer"><img src="https://books.google.com/googlebooks/images/poweredby.png" alt="Powered by Google" /></a></p>
      </component>

      <TmdbAttribution v-if="activeMediaType === 'movie' || activeMediaType === 'tv' || isAll && (displayGroups.length || previewSources.has('tmdb'))" />
      <IgdbAttribution v-if="gameProvider === 'igdb' && canUseIgdb" />
      <RawgAttribution v-if="activeMediaType === 'game' && gameProvider === 'rawg' || isAll && (displayGroups.length || previewSources.has('rawg'))" />
    </section>
  </div>
</template>

<style scoped>
.discover-toolbar :deep(.media-type-selector--all) { margin-bottom: 0; }
.all-discovery .discovery-search__form { grid-column: 1 / -1; }
.all-discovery-group { padding-block: 1.25rem 1.75rem; border-top: 1px solid var(--color-border); min-width: 0; }
.all-discovery-group h3 { margin: 0; font-size: 1.25rem; }
.all-group-feedback p { margin: 0.5rem 0 1rem; color: var(--color-text-muted); }
.all-group-feedback .discovery-search__error { color: var(--color-danger-ink); }
.all-discovery-group .google-attribution { margin-top: 1rem; }
.search-preview, .search-preview-list { grid-column: 1 / -1; min-width: 0; overflow-wrap: anywhere; }
.search-preview p { margin: 0.75rem 0 0; font-size: 0.875rem; color: var(--color-text-muted); }
.search-preview-list { list-style: none; margin: 0; padding: 0; }
.search-preview-list li { display: flex; flex-wrap: wrap; align-items: baseline; column-gap: 0.5rem; border-bottom: 1px solid var(--color-border); }
.search-preview-list a { display: inline-flex; align-items: center; min-height: 44px; min-width: 0; }
.search-preview-list span { font-size: 0.8125rem; color: var(--color-text-muted); }
</style>
