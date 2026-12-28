<script setup>
import { gameVariant } from '../../src/domain/igdb.js'
import MediaArtwork from '../../src/components/MediaArtwork.vue'
import MediaTypeIcon from '../../src/components/MediaTypeIcon.vue'
import { CUSTOM_MEDIA_SOURCE } from '../../src/domain/tierListCustomMedia.js'

defineProps({ media: { type: Object, required: true }, noReferrer: Boolean, heading: { type: String, default: 'h3' } })
const singular = { movie: 'Movie', tv: 'TV show', game: 'Game', book: 'Book' }
</script>

<template>
  <article class="tier-media-card" :aria-label="media.title">
    <MediaArtwork :media="media" :linked="false" :no-referrer="noReferrer || media.source === CUSTOM_MEDIA_SOURCE" />
    <component :is="heading" class="tier-media-title">{{ media.title }}</component>
    <p class="tier-media-type" :data-type="media.mediaType">
      <MediaTypeIcon :type="media.mediaType" />{{ singular[media.mediaType] }}
    </p>
    <p v-if="gameVariant(media)" class="tier-custom-card-label">{{ gameVariant(media) }}</p>
    <p v-if="media.source === CUSTOM_MEDIA_SOURCE" class="tier-custom-card-label">Custom<span v-if="media.year !== null"> · {{ media.year }}</span></p>
    <slot />
  </article>
</template>

<style scoped>
.tier-custom-card-label { overflow-wrap: anywhere; margin: 0; color: var(--color-text-muted); font-size: var(--text-xs); }
</style>
