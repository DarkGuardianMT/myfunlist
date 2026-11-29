<script setup>
import MediaArtwork from '../../src/components/MediaArtwork.vue'
import MediaTypeIcon from '../../src/components/MediaTypeIcon.vue'
import { CUSTOM_MEDIA_SOURCE } from '../../src/domain/tierListCustomMedia.js'

defineProps({ media: { type: Object, required: true } })
const singular = { movie: 'Movie', tv: 'TV show', game: 'Game', book: 'Book' }
</script>

<template>
  <article class="tier-media-card" :aria-label="media.title">
    <MediaArtwork :media="media" :linked="false" :no-referrer="media.source === CUSTOM_MEDIA_SOURCE" />
    <h3 class="tier-media-title">{{ media.title }}</h3>
    <p class="tier-media-type" :data-type="media.mediaType">
      <MediaTypeIcon :type="media.mediaType" />{{ singular[media.mediaType] }}
    </p>
    <p v-if="media.source === CUSTOM_MEDIA_SOURCE" class="tier-custom-card-label">Custom<span v-if="media.year !== null"> · {{ media.year }}</span></p>
    <slot />
  </article>
</template>

<style scoped>
.tier-custom-card-label { margin: 0; color: var(--color-text-muted); font-size: var(--text-xs); }
</style>
