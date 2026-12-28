<script setup>
import IgdbAttribution from '../components/IgdbAttribution.vue'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import TierMediaCard from '../../prototypes/tier-lists/TierMediaCard.vue'
import '../../prototypes/tier-lists/tier-lists.css'
import RawgAttribution from '../components/RawgAttribution.vue'
import TmdbAttribution from '../components/TmdbAttribution.vue'
import { getSharedList } from '../services/listSharing.js'

const route = useRoute()
const list = ref(null)
const loading = ref(true)
const error = ref('')
const tierList = computed(() => route.params.kind === 'tier-lists')
const ranks = computed(() => list.value && tierList.value
  ? [...list.value.tiers, { name: 'Unranked', color: 'Slate', items: list.value.unranked }] : [])
const items = computed(() => tierList.value ? ranks.value.flatMap(rank => rank.items) : list.value?.items ?? [])
let requestId = 0

async function load() {
  const id = ++requestId
  list.value = null
  error.value = ''
  loading.value = true
  try {
    const result = await getSharedList(route.params.kind, route.hash.slice(1))
    if (requestId === id) list.value = result
  } catch (failure) {
    if (requestId === id) error.value = failure.status === 404 ? 'missing' : 'retry'
  } finally {
    if (requestId === id) loading.value = false
  }
}

watch(() => [route.params.kind, route.hash], load, { immediate: true, flush: 'sync' })
onBeforeUnmount(() => { requestId++ })
</script>

<template>
  <div class="list-detail-page shared-list">
    <p v-if="loading" class="library-empty" role="status">Loading shared list…</p>
    <section v-else-if="error" class="library-empty" aria-labelledby="shared-list-unavailable">
      <h1 id="shared-list-unavailable">Shared list unavailable</h1>
      <p v-if="error === 'missing'">This link is invalid or sharing has ended.</p>
      <template v-else>
        <p>Could not load this shared list.</p>
        <button class="text-button" type="button" @click="load">Try again</button>
      </template>
    </section>
    <template v-else-if="list">
      <header class="shared-heading">
        <p class="cinematic-eyebrow">{{ list.visibility === 'public' ? 'Public' : 'Unlisted' }} {{ tierList ? 'Tier List' : 'Custom List' }}</p>
        <h1>{{ list.title }}</h1>
        <p v-if="list.description" class="list-detail-description">{{ list.description }}</p>
      </header>
      <div v-if="tierList" class="tier-board">
        <section v-for="(rank, index) in ranks" :key="index" class="tier-lane" :data-color="rank.color"
          :aria-labelledby="'shared-rank-' + index">
          <header class="tier-lane-heading">
            <div>
              <h2 :id="'shared-rank-' + index">{{ rank.name }}</h2>
              <p>{{ rank.items.length }} {{ rank.items.length === 1 ? 'item' : 'items' }}</p>
            </div>
          </header>
          <ul v-if="rank.items.length" class="tier-card-grid">
            <li v-for="(item, position) in rank.items" :key="position">
              <TierMediaCard :media="item" no-referrer />
            </li>
          </ul>
          <p v-else class="tier-lane-empty">No items</p>
        </section>
      </div>
      <ul v-else-if="items.length" class="shared-card-grid">
        <li v-for="(item, index) in items" :key="index"><TierMediaCard :media="item" heading="h2" no-referrer /></li>
      </ul>
      <p v-else class="library-empty">This list is empty.</p>
      <TmdbAttribution v-if="items.some(item => item.source === 'tmdb')" />
      <RawgAttribution v-if="items.some(item => item.source === 'rawg')" />
      <IgdbAttribution v-if="items.some(item => item.source === 'igdb')" />
    </template>
  </div>
</template>

<style scoped>
.shared-heading { overflow-wrap: anywhere; }
.shared-heading h1 { margin: 0; }
.shared-heading .list-detail-description { margin: 0.65rem 0 0; white-space: pre-line; }
.shared-card-grid {
  display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 8rem), 1fr));
  gap: 1rem; padding: 0; list-style: none;
}
.shared-card-grid li { min-width: 0; }
.shared-list :deep(.tier-media-title) { display: block; max-block-size: none; }
</style>
