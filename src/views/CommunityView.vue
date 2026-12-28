<script setup>
import IgdbAttribution from '../components/IgdbAttribution.vue'
import { computed, nextTick, onMounted, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import ProfileAvatar from '../components/ProfileAvatar.vue'
import PublicListCard from '../components/PublicListCard.vue'
import TmdbAttribution from '../components/TmdbAttribution.vue'
import RawgAttribution from '../components/RawgAttribution.vue'
import { tierProfilesEnabled } from '../services/publicProfiles.js'
import { communityMedia, communityRouteQuery, communitySorts, communityTabs, getCommunityPage,
  MAX_COMMUNITY_QUERY, normalizeCommunitySearch, readCommunityQuery } from '../services/community.js'
import { moveTabFocus } from '../utils/tabFocus.js'
import { useAuth } from '../composables/useAuth.js'
import { authLocation } from '../router/authReturn.js'

const route = useRoute()
const router = useRouter()
const { currentUser, isAuthLoading } = useAuth()
const tierAvailable = ref(null)
const tierEnabled = computed(() => tierProfilesEnabled && tierAvailable.value !== false)
const selection = computed(() => readCommunityQuery(route.query, tierEnabled.value))
const tabs = computed(() => communityTabs.filter(tab => tab.key !== 'tier-lists'
  || (tierEnabled.value && (tierAvailable.value === true || selection.value.kind === 'tier-lists'))))
const search = ref('')
const searchInput = ref(null)
const result = ref(null)
const error = ref(null)
const loading = ref(true)
let requestId = 0

const items = computed(() => result.value?.items ?? [])
const sources = computed(() => new Set(items.value.flatMap(item => [
  ...(item.artwork?.map(image => image.source) ?? []), ...(item.coverSources ?? []),
])))
const sorts = computed(() => communitySorts.filter(sort => sort.value !== 'relevance' || selection.value.q))
const activeLabel = computed(() => tabs.value.find(tab => tab.key === selection.value.kind).label)
const emptyCreate = computed(() => {
  const { kind, media, q, page } = selection.value
  if (q || media || page > 1 || kind === 'people' || isAuthLoading.value) return null
  const tier = kind === 'tier-lists'
  if (tier && !tierEnabled.value) return null
  const path = tier ? '/tier-lists/new' : '/lists?create=1'
  const label = tier ? 'Create a tier list' : 'Create a list'
  return currentUser.value ? { to: path, label }
    : { to: authLocation('/login', path), label: `Log in to ${label.toLowerCase()}` }
})
const emptyMessage = computed(() => {
  if (selection.value.page > 1) return 'There are no results on this page.'
  if (selection.value.media) return 'No lists match the selected media filter.'
  if (selection.value.q) return 'No results match your search.'
  return {
    lists: 'There are no public custom lists yet.',
    'tier-lists': 'There are no public tier lists yet.',
    people: 'There are no public profiles yet.',
  }[selection.value.kind]
})

function location(state) {
  return { name: 'community', query: communityRouteQuery(state) }
}

async function fallBackFromTier(state) {
  await router.replace(location({ ...state, kind: 'lists', page: 1 }))
  tierAvailable.value = false
}

async function load(state = selection.value) {
  const sequence = ++requestId
  loading.value = true
  error.value = null
  result.value = null
  try {
    const response = await getCommunityPage(state)
    if (sequence !== requestId) return
    if (state.kind === 'tier-lists' && !response.tierListsEnabled) {
      await fallBackFromTier(state)
      return
    }
    tierAvailable.value = response.tierListsEnabled
    result.value = response
  } catch (failure) {
    if (sequence !== requestId) return
    if (state.kind === 'tier-lists' && failure.code === 'community_kind_unavailable') {
      await fallBackFromTier(state)
      return
    }
    error.value = failure
  } finally {
    if (sequence === requestId) loading.value = false
  }
}

function go(changes) {
  const state = { ...selection.value, page: 1, ...changes }
  if (state.kind === 'people') state.media = ''
  return router.push(location(state))
}

function submit(value) {
  const q = normalizeCommunitySearch(value)
  const sort = readCommunityQuery({ q, sort: route.query.sort }, tierEnabled.value).sort
  search.value = q
  if (q === selection.value.q && selection.value.page === 1 && sort === selection.value.sort) {
    load()
  } else {
    go({ q, sort })
  }
}

function clearSearch() {
  submit('')
  searchInput.value?.focus()
}

function retry() {
  document.getElementById(`community-panel-${selection.value.kind}`)?.focus({ preventScroll: true })
  load()
}

function pageLocation(page) {
  return location({ ...selection.value, page })
}

watch(() => selection.value.q, q => { search.value = q }, { immediate: true })
watch([
  () => route.name,
  () => selection.value.kind,
  () => selection.value.q,
  () => selection.value.media,
  () => selection.value.sort,
  () => selection.value.page,
], ([name, kind, q, media, sort, page], [, , , , , previousPage]) => {
  if (name !== 'community') return
  const state = { kind, q, media, sort, page }
  if (route.query.kind === 'tier-lists' && !tierEnabled.value) router.replace(location(state))
  load(state)
  if (previousPage !== undefined && previousPage !== page) {
    nextTick(() => document.getElementById(`community-panel-${kind}`)?.focus({ preventScroll: true }))
  }
}, { immediate: true })

function restore(event) {
  if (event.persisted) load()
}

onMounted(() => window.addEventListener('pageshow', restore))
onBeforeUnmount(() => {
  requestId++
  window.removeEventListener('pageshow', restore)
})
</script>

<template>
  <section class="community" aria-labelledby="community-title">
    <header class="community-hero">
      <h1 id="community-title">Community</h1>
      <p>Discover collections, rankings and people who share your interests.</p>
      <form class="community-search" role="search" aria-label="Community search" @submit.prevent="submit(search)">
        <input ref="searchInput" v-model="search" type="search" aria-label="Search Community" placeholder="Search lists and people"
          :maxlength="MAX_COMMUNITY_QUERY" />
        <button type="submit" class="community-submit">Search</button>
        <button v-if="search || selection.q" type="button" class="text-button" @click="clearSearch">Clear search</button>
      </form>
    </header>

    <div class="community-toolbar">
      <div class="community-tabs" role="tablist" aria-label="Community content">
        <button v-for="(tab, index) in tabs" :id="`community-tab-${tab.key}`" :key="tab.key" type="button"
          role="tab" :aria-selected="selection.kind === tab.key" :tabindex="selection.kind === tab.key ? 0 : -1"
          :aria-controls="`community-panel-${tab.key}`" @click="tab.key !== selection.kind && go({ kind: tab.key })"
          @keydown="moveTabFocus($event, index)">{{ tab.label }}</button>
      </div>
      <div class="community-filters">
        <label v-if="selection.kind !== 'people'">Media type
          <select :value="selection.media" @change="go({ media: $event.target.value })">
            <option v-for="option in communityMedia" :key="option.value" :value="option.value">{{ option.label }}</option>
          </select>
        </label>
        <label>Sort by
          <select :value="selection.sort" @change="go({ sort: $event.target.value })">
            <option v-for="option in sorts" :key="option.value" :value="option.value">{{ option.label }}</option>
          </select>
        </label>
      </div>
    </div>

    <div v-for="tab in tabs" v-show="selection.kind === tab.key" :id="`community-panel-${tab.key}`" :key="tab.key"
      :aria-labelledby="`community-tab-${tab.key}`" role="tabpanel" tabindex="0">
      <div v-if="selection.kind === tab.key">
        <p v-if="loading" class="library-empty" role="status">
          {{ selection.page > 1 ? `Loading page ${selection.page}…` : `Loading ${activeLabel.toLowerCase()}…` }}
        </p>
        <div v-else-if="error" class="library-empty">
          <p v-if="error.status === 429" role="alert">
            Too many Community requests. {{ error.retryAfter ? `Try again in ${error.retryAfter} seconds.` : 'Please try again shortly.' }}
          </p>
          <p v-else role="alert">Could not load Community results. Please try again.</p>
          <button type="button" class="text-button" @click="retry">Retry</button>
        </div>
        <div v-else-if="!items.length" class="library-empty">
          <p role="status">{{ emptyMessage }}</p>
          <RouterLink v-if="emptyCreate" class="inline-link community-empty-action" :to="emptyCreate.to">{{ emptyCreate.label }}</RouterLink>
          <RouterLink v-else class="inline-link community-empty-action" to="/discover">Explore Discover</RouterLink>
        </div>
        <ul v-else-if="selection.kind === 'people'" class="community-grid">
          <li v-for="person in items" :key="person.username" class="list-summary-card">
            <RouterLink class="community-person" :to="{ name: 'public-profile', params: { username: person.username } }">
              <div class="community-person-identity">
                <ProfileAvatar :name="person.displayName || person.username" :url="person.avatarUrl" />
                <div>
                  <h2>{{ person.displayName || person.username }}</h2>
                  <p class="community-handle">@{{ person.username }}</p>
                </div>
              </div>
              <p v-if="person.biography" class="community-biography">{{ person.biography }}</p>
              <div class="community-counts">
                <span>{{ person.counts.lists }} Public Custom {{ person.counts.lists === 1 ? 'List' : 'Lists' }}</span>
                <span v-if="tierEnabled && person.counts['tier-lists'] != null">
                  {{ person.counts['tier-lists'] }} Public Tier {{ person.counts['tier-lists'] === 1 ? 'List' : 'Lists' }}
                </span>
              </div>
            </RouterLink>
          </li>
        </ul>
        <ul v-else class="community-grid">
          <PublicListCard v-for="item in items" :key="item.shareToken" :item="item" :kind="selection.kind" heading="h2">
            <RouterLink class="community-owner" :to="{ name: 'public-profile', params: { username: item.owner.username } }">
              {{ item.owner.displayName || `@${item.owner.username}` }}
            </RouterLink>
          </PublicListCard>
        </ul>

        <nav v-if="!loading && (selection.page > 1 || result?.nextPage)" class="community-pagination" aria-label="Community result pages">
          <RouterLink v-if="selection.page > 1" :to="pageLocation(selection.page - 1)">Previous</RouterLink>
          <span>Page {{ selection.page }}</span>
          <RouterLink v-if="result?.nextPage" :to="pageLocation(result.nextPage)">Next</RouterLink>
        </nav>
        <TmdbAttribution v-if="sources.has('tmdb')" />
        <RawgAttribution v-if="sources.has('rawg')" />
        <IgdbAttribution v-if="sources.has('igdb')" />
      </div>
    </div>
  </section>
</template>

<style scoped>
.community { max-width: 1140px; margin-inline: auto; }
.community-hero {
  padding: clamp(1.25rem, 4vw, 2.5rem);
  margin-bottom: 1.5rem;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-card);
  background: radial-gradient(ellipse at 0 0, var(--color-primary-soft), transparent 76%), var(--color-surface);
}
.community-hero h1 { margin: 0; font-size: clamp(2.35rem, 6vw, 4rem); line-height: 1.05; letter-spacing: -0.045em; }
.community-hero p { margin: 0.75rem 0 1.25rem; color: var(--color-text-muted); }
.community-search { display: flex; flex-wrap: wrap; align-items: center; gap: 0.6rem; }
.community-search input, .community-filters select {
  min-width: 0; min-height: 44px; padding: 0.55rem 0.75rem; border: 1px solid var(--color-control-border);
  border-radius: var(--radius-control); background: var(--color-surface); color: var(--color-text); font: inherit;
}
.community-search input { width: min(100%, 29rem); flex: 0 1 29rem; }
.community-search button { min-height: 44px; }
.community-submit {
  padding-inline: 1.1rem; border: 1px solid transparent; border-radius: var(--radius-control);
  background: var(--color-primary); color: var(--color-on-primary); font: inherit; font-weight: 650; cursor: pointer;
}
.community-toolbar {
  display: flex; flex-wrap: wrap; align-items: end; justify-content: space-between;
  gap: 0.75rem 1rem; border-bottom: 1px solid var(--color-border); margin-bottom: 1.2rem;
}
.community-tabs { display: flex; max-width: 100%; }
.community-tabs button {
  min-height: 44px; padding: 0.6rem clamp(0.55rem, 2.3vw, 1rem); border: 0; border-bottom: 3px solid transparent;
  background: transparent; color: var(--color-text-muted); font: inherit; font-size: 0.9rem; font-weight: 650; cursor: pointer;
}
.community-tabs button[aria-selected='true'] { color: var(--color-primary-ink); border-bottom-color: currentColor; }
.community-filters { display: flex; flex-wrap: wrap; gap: 0.6rem; padding-bottom: 0.6rem; }
.community-filters label { display: grid; gap: 0.2rem; color: var(--color-text-muted); font-size: 0.8rem; }
.community-filters select { max-width: 100%; font-size: 0.875rem; }
.community-empty-action { display: inline-flex; align-items: center; min-height: 44px; }
.community-grid {
  display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 17.5rem), 1fr));
  gap: 1rem; margin: 0; padding: 0; list-style: none;
}
.community-owner {
  display: flex; align-items: center; min-height: 44px; padding: 0.65rem 1.15rem; border-top: 1px solid var(--color-border);
  color: var(--color-primary-ink); font-size: 0.875rem; font-weight: 650; overflow-wrap: anywhere;
}
.community-person {
  display: flex; flex-direction: column; height: 100%; padding: 1.15rem; color: var(--color-text);
  text-decoration: none; overflow-wrap: anywhere;
}
.community-person-identity { display: flex; align-items: center; gap: 0.75rem; }
.community-person h2 { margin: 0; font-size: 1.2rem; }
.community-person:hover h2 { color: var(--color-primary-ink); }
.community-handle { margin: 0.2rem 0 0; color: var(--color-primary-ink); font-size: 0.875rem; }
.community-biography { margin: 0.8rem 0 0; color: var(--color-text-muted); white-space: pre-line; }
.community-counts {
  display: flex; flex-wrap: wrap; gap: 0.35rem 0.8rem; margin-top: auto; padding-top: 1rem;
  color: var(--color-text-muted); font-size: 0.8rem;
}
.community-pagination { display: flex; align-items: center; justify-content: center; gap: 1rem; margin-top: 1rem; }
.community-pagination a { display: inline-flex; align-items: center; min-height: 44px; color: var(--color-primary-ink); }
.community-person:focus-visible, .community-owner:focus-visible {
  outline: 2px solid var(--color-primary-ink); outline-offset: -3px;
}
.community :is(button, input, select, [role='tabpanel']):focus-visible {
  outline: 2px solid var(--color-primary-ink); outline-offset: 2px;
}
@media (max-width: 640px) {
  .community-search input { width: auto; flex: 1 1 8rem; }
}
</style>
