<script setup>
import IgdbAttribution from './IgdbAttribution.vue'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useId } from 'vue'
import ProfileAvatar from './ProfileAvatar.vue'
import PublicListCard from './PublicListCard.vue'
import RawgAttribution from './RawgAttribution.vue'
import TmdbAttribution from './TmdbAttribution.vue'
import { tierProfilesEnabled } from '../services/publicProfiles.js'
import { moveTabFocus } from '../utils/tabFocus.js'

const props = defineProps({
  loadPage: { type: Function, required: true },
  draft: { type: Object, default: null },
})

const id = useId()
const result = ref(null)
const kind = ref('lists')
const cursors = ref([null])
const state = ref('loading')
let requestId = 0

const customTab = { key: 'lists', label: 'Custom Lists', singular: 'Custom List' }
const tierTab = { key: 'tier-lists', label: 'Tier Lists', singular: 'Tier List' }
const tabs = computed(() => tierProfilesEnabled && result.value?.tierListsEnabled ? [customTab, tierTab] : [customTab])
const profile = computed(() => props.draft ?? result.value?.profile)
const name = computed(() => profile.value?.displayName || profile.value?.username || 'Your profile')
const tabName = computed(() => tabs.value.find(tab => tab.key === kind.value)?.label ?? 'Custom Lists')
const items = computed(() => state.value === 'ready' ? result.value.items : [])
const empty = computed(() => tabs.value.every(tab => result.value.counts[tab.key] === 0))
const sources = computed(() => new Set(items.value.flatMap(item => [
  ...item.artwork.map(image => image.source), ...(item.coverSources ?? []),
])))

async function load({ focus = false } = {}) {
  const sequence = ++requestId
  state.value = 'loading'
  try {
    const page = await props.loadPage(kind.value, cursors.value.at(-1))
    if (sequence !== requestId) return
    if (kind.value === 'tier-lists' && !page.tierListsEnabled) {
      kind.value = 'lists'
      cursors.value = [null]
      result.value = page
      await load({ focus })
      return
    }
    result.value = page
    state.value = 'ready'
  } catch (error) {
    if (sequence !== requestId) return
    state.value = error.status === 404 ? 'missing' : 'error'
    if (state.value === 'missing') result.value = null
  }
  if (focus) {
    await nextTick()
    if (sequence !== requestId) return
    const target = result.value ? `${id}-${kind.value}-panel` : `${id}-heading`
    document.getElementById(target)?.focus()
  }
}

function pick(key) {
  if (kind.value === key) return
  kind.value = key
  cursors.value = [null]
  load()
}

function changePage(next) {
  if (next) cursors.value.push(result.value.nextCursor)
  else cursors.value.pop()
  load({ focus: true })
}

function restore(event) {
  if (!event.persisted) return
  cursors.value = [null]
  kind.value = 'lists'
  result.value = null
  load()
}

onMounted(() => {
  window.addEventListener('pageshow', restore)
  load()
})
onBeforeUnmount(() => {
  requestId++
  window.removeEventListener('pageshow', restore)
})
</script>

<template>
  <section class="public-profile" :aria-labelledby="result || state !== 'loading' ? `${id}-heading` : undefined">
    <p v-if="!result && state === 'loading'" class="library-empty" role="status">Loading profile…</p>
    <section v-else-if="!result" class="library-empty">
      <h1 :id="`${id}-heading`" tabindex="-1">{{ state === 'missing' ? 'Profile not found' : 'Profile unavailable' }}</h1>
      <p v-if="state === 'missing'">This profile is unavailable at this address.</p>
      <template v-else>
        <p role="alert">Could not load this profile.</p>
        <button class="text-button" type="button" @click="load({ focus: true })">Retry</button>
      </template>
    </section>
    <template v-else>
      <header class="public-profile-header">
        <ProfileAvatar :name="name" :url="profile.avatarUrl" />
        <div class="public-profile-identity">
          <h1 :id="`${id}-heading`">{{ name }}</h1>
          <p v-if="profile.username" class="public-profile-handle">@{{ profile.username }}</p>
          <p v-if="profile.biography" class="public-profile-bio">{{ profile.biography }}</p>
          <ul class="public-profile-counts">
            <li v-for="tab in tabs" :key="tab.key">
              <strong>{{ result.counts[tab.key] }}</strong> Public {{ result.counts[tab.key] === 1 ? tab.singular : tab.label }}
            </li>
          </ul>
        </div>
      </header>

      <div v-if="tabs.length > 1" class="public-profile-tabs" role="tablist" aria-label="Public lists">
        <button v-for="(tab, index) in tabs" :id="`${id}-${tab.key}-tab`" :key="tab.key" type="button"
          role="tab" :aria-selected="kind === tab.key" :tabindex="kind === tab.key ? 0 : -1"
          :aria-controls="`${id}-${tab.key}-panel`" @click="pick(tab.key)" @keydown="moveTabFocus($event, index)">
          {{ tab.label }}
        </button>
      </div>
      <div v-for="tab in tabs" v-show="kind === tab.key" :id="`${id}-${tab.key}-panel`" :key="tab.key"
        :role="tabs.length > 1 ? 'tabpanel' : 'region'"
        :aria-labelledby="tabs.length > 1 ? `${id}-${tab.key}-tab` : `${id}-lists-title`"
        :tabindex="tabs.length > 1 ? 0 : -1">
        <template v-if="kind === tab.key">
          <h2 v-if="tabs.length === 1" :id="`${id}-lists-title`">Public Custom Lists</h2>
          <p v-if="state === 'loading'" class="library-empty" role="status">Loading {{ tabName }}…</p>
          <div v-else-if="state === 'error'" class="library-empty">
            <p role="alert">Could not load these lists.</p>
            <button class="text-button" type="button" @click="load({ focus: true })">Retry</button>
          </div>
          <div v-else>
            <p v-if="empty" class="library-empty" role="status">There are no public lists yet.</p>
            <p v-else-if="!items.length" class="library-empty" role="status">
              {{ cursors.length > 1 ? 'There are no lists on this page.' : `There are no public ${tabName.toLowerCase()} yet.` }}
            </p>
            <ul v-else class="list-summary-grid public-profile-grid" :aria-label="`Public ${tabName}`">
              <PublicListCard v-for="item in items" :key="item.shareToken" :item="item" :kind="kind"
                :heading="tabs.length > 1 ? 'h2' : 'h3'" />
            </ul>
            <nav v-if="cursors.length > 1 || result.nextCursor" class="public-profile-pagination" aria-label="List pages">
              <button type="button" class="text-button" :disabled="cursors.length === 1" @click="changePage(false)">Previous</button>
              <span role="status">Page {{ cursors.length }}</span>
              <button type="button" class="text-button" :disabled="!result.nextCursor" @click="changePage(true)">Next</button>
            </nav>
            <TmdbAttribution v-if="sources.has('tmdb')" />
            <RawgAttribution v-if="sources.has('rawg')" />
            <IgdbAttribution v-if="sources.has('igdb')" />
          </div>
        </template>
      </div>
    </template>
  </section>
</template>

<style scoped>
.public-profile { width: 100%; max-width: 1140px; margin-inline: auto; }
.public-profile-header {
  --profile-avatar-size: clamp(5rem, 11vw, 7rem);
  --profile-initials-size: clamp(1.65rem, 4vw, 2.5rem);
  display: flex;
  align-items: flex-start;
  gap: clamp(1rem, 3.5vw, 2rem);
  padding: clamp(1.25rem, 4vw, 2.5rem);
  margin-bottom: 1.5rem;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-card);
  background: radial-gradient(ellipse at 0 0, var(--color-primary-soft), transparent 72%), var(--color-surface);
}
.public-profile-identity { min-width: 0; overflow-wrap: anywhere; }
.public-profile-header h1 { margin: 0; font-size: clamp(1.85rem, 4vw, 3.25rem); letter-spacing: -0.045em; line-height: 1.05; }
.public-profile-handle { margin: 0.45rem 0 0; color: var(--color-primary-ink); font-weight: 600; }
.public-profile-bio { max-width: 64ch; margin: 0.9rem 0 0; white-space: pre-wrap; line-height: 1.6; }
.public-profile-counts { display: flex; flex-wrap: wrap; gap: 0.5rem 1rem; margin: 1rem 0 0; padding: 0; list-style: none; color: var(--color-text-muted); font-size: 0.875rem; }
.public-profile-counts strong { color: var(--color-text); }
.public-profile-tabs { display: flex; gap: 0.5rem; border-bottom: 1px solid var(--color-border); margin-bottom: 1.2rem; }
.public-profile-tabs button {
  min-height: 44px; padding: 0.6rem 1rem; background: transparent; border: 0; border-bottom: 3px solid transparent;
  color: var(--color-text-muted); font-weight: 600; cursor: pointer;
}
.public-profile-tabs button[aria-selected='true'] { color: var(--color-primary-ink); border-bottom-color: currentColor; }
.public-profile-grid { display: grid; margin: 0; padding: 0; list-style: none; }
.public-profile-pagination { display: flex; align-items: center; justify-content: center; flex-wrap: wrap; gap: 1rem; margin-top: 1rem; }
.public-profile-pagination button { min-height: 44px; }
.public-profile-pagination button:disabled { opacity: 0.55; cursor: default; }
@media (max-width: 520px) {
  .public-profile-header { flex-direction: column; }
  .public-profile-grid { grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr)); }
}
</style>
