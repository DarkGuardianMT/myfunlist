<script setup>
import MediaArtwork from './MediaArtwork.vue'
import MediaTypeIcon from './MediaTypeIcon.vue'
import TierListCover from './TierListCover.vue'
import '../../prototypes/tier-lists/tier-lists.css'

defineProps({
  item: { type: Object, required: true },
  kind: { type: String, required: true },
  heading: { type: String, default: 'h3' },
})
</script>

<template>
  <li class="list-summary-card public-list-summary">
    <RouterLink class="public-list-card"
      :to="{ name: 'shared-list', params: { kind }, hash: '#' + item.shareToken }">
      <TierListCover :cover-id="kind === 'tier-lists' ? item.coverId : null" :share-token="item.shareToken">
        <div class="list-art" aria-hidden="true">
          <MediaArtwork v-for="(image, index) in item.artwork" :key="index" :media="image" :linked="false" no-referrer />
          <span v-if="!item.artwork.length" class="list-art__empty">
            <MediaTypeIcon :type="kind === 'tier-lists' ? 'game' : 'book'" />No artwork
          </span>
          <div v-if="item.tierColors.length" class="public-list-tiers">
            <span v-for="(color, index) in item.tierColors" :key="index" :data-color="color" />
          </div>
        </div>
      </TierListCover>
      <div class="list-summary-card__body">
        <p class="list-meta">{{ kind === 'tier-lists' ? 'Tier List' : 'Custom List' }} · {{ item.itemCount }} {{ item.itemCount === 1 ? 'item' : 'items' }}</p>
        <component :is="heading" class="public-list-title">{{ item.title }}</component>
        <p v-if="item.description" class="list-summary-description">{{ item.description }}</p>
      </div>
    </RouterLink>
    <slot />
  </li>
</template>

<style scoped>
.public-list-summary { display: flex; flex-direction: column; min-width: 0; }
.public-list-card { display: block; flex: 1; color: var(--color-text); text-decoration: none; overflow-wrap: anywhere; }
.public-list-card:focus-visible { outline: 2px solid var(--color-primary-ink); outline-offset: -3px; }
.public-list-card:hover .public-list-title, .public-list-card:focus-visible .public-list-title { color: var(--color-primary-ink); }
.public-list-title { margin: 0 0 0.5rem; font-size: 1.35rem; letter-spacing: -0.035em; }
.public-list-card .list-art { height: clamp(8.5rem, 17vw, 12rem); padding: 1rem; }
.public-list-card .list-art :deep(.media-artwork) { width: 5.25rem; height: 100%; flex: 0 1 5.25rem; }
.public-list-card .list-summary-card__body { padding: 1rem 1.15rem 1.25rem; }
.public-list-card .list-meta { margin: 0 0 0.3rem; color: var(--color-text-muted); }
.public-list-card .list-summary-description { margin: 0; white-space: pre-line; color: var(--color-text-muted); }
.public-list-tiers { display: flex; flex-direction: column; gap: 0.25rem; position: absolute; inset: 1rem auto auto 1rem; }
.public-list-tiers span { background: var(--tier-color); width: 1.1rem; height: 0.3rem; border-radius: 0.2rem; }
</style>
