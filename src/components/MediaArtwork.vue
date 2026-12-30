<script setup>
import { computed, ref, shallowRef, watch, watchPostEffect } from 'vue'
import { RouterLink } from 'vue-router'
import { mediaArtwork } from '../domain/igdb.js'
import { getMediaDetailRoute } from '../domain/mediaIdentity.js'
import MediaTypeIcon from './MediaTypeIcon.vue'

const props = defineProps({
  media: { type: Object, required: true },
  alt: { type: String, default: '' },
  linked: { type: Boolean, default: true },
  badge: { type: Boolean, default: false },
  fallbackLabel: { type: String, default: '' },
  noReferrer: { type: Boolean, default: false },
})
const failed = ref(false)
const foreground = shallowRef(null)
const loadedImage = shallowRef(null)
const source = computed(() => mediaArtwork(props.media))
const imageKey = computed(() => `${props.noReferrer}:${source.value}`)
const rawgGame = computed(() => props.media.mediaType === 'game' && props.media.source === 'rawg')
const backdrop = computed(() => rawgGame.value && !props.noReferrer && isCurrentImage(loadedImage.value)
  ? source.value : null)
const route = computed(() => props.linked && source.value && !failed.value ? getMediaDetailRoute(props.media) : null)
const typeLabel = computed(() => ({ book: 'Book', movie: 'Movie', tv: 'TV show', game: 'Game' })[props.media.mediaType])
const fallback = computed(() => props.fallbackLabel || ({ book: 'No cover', movie: 'No poster', tv: 'No poster', game: 'No artwork' })[props.media.mediaType] || 'No artwork')
watch(imageKey, () => { failed.value = false }, { flush: 'sync' })
watch(foreground, image => {
  if (loadedImage.value !== image) loadedImage.value = null
}, { flush: 'sync' })

function isCurrentImage(image) {
  return image && image === foreground.value && image.getAttribute('src') === source.value
    && image.getAttribute('referrerpolicy') === (props.noReferrer ? 'no-referrer' : null)
}

function imageLoaded(image) {
  if (isCurrentImage(image) && image.naturalWidth > 0) loadedImage.value = image
}

function imageFailed(image) {
  if (!isCurrentImage(image)) return
  loadedImage.value = null
  failed.value = true
}

// Een browsercache kan het resultaat al hebben voordat de img-ref beschikbaar is.
watchPostEffect(() => {
  const image = foreground.value
  if (!image?.complete) return
  if (image.naturalWidth > 0) imageLoaded(image)
  else imageFailed(image)
})
</script>

<template>
  <component :is="route ? RouterLink : 'div'" class="media-artwork" :class="{ 'media-artwork--game-portrait': rawgGame }"
    :data-type="media.mediaType" :to="route || undefined" :aria-label="route ? `View details for ${media.title}` : undefined">
    <template v-if="source && !failed">
      <span v-if="backdrop" class="media-artwork__backdrop" :style="{ backgroundImage: `url(${JSON.stringify(backdrop)})` }" aria-hidden="true" />
      <img :key="imageKey" ref="foreground" class="media-artwork__image" :referrerpolicy="noReferrer ? 'no-referrer' : undefined" :src="source"
        :alt="alt || `Artwork for ${media.title}`" loading="lazy" decoding="async"
        @load="imageLoaded($event.currentTarget)" @error="imageFailed($event.currentTarget)" />
    </template>
    <span v-else class="media-artwork__fallback"><MediaTypeIcon :type="media.mediaType" /><span>{{ fallback }}</span></span>
    <span v-if="badge" class="media-artwork__badge"><MediaTypeIcon :type="media.mediaType" />{{ typeLabel }}</span>
  </component>
</template>

<style scoped>
.media-artwork { position: relative; display: flex; align-items: center; justify-content: center; min-width: 0; width: 100%; aspect-ratio: 2 / 3; overflow: hidden; border: 1px solid var(--color-border); border-radius: var(--radius-card); background: var(--color-artwork, var(--color-surface-soft)); text-decoration: none; }
.media-artwork img { display: block; width: 100%; height: 100%; object-fit: contain; }
.media-artwork[data-type='book'] img { padding: 0.4rem; }
.media-artwork--game-portrait { isolation: isolate; }
.media-artwork--game-portrait::after { content: ''; position: absolute; inset: 0; background: linear-gradient(180deg, #10131020, #10131005 50%, #10131080); z-index: -1; }
.media-artwork .media-artwork__backdrop { position: absolute; inset: 0; z-index: -2; background-size: cover; background-position: center; filter: blur(18px); opacity: 0.6; transform: scale(1.18); }
.media-artwork--game-portrait .media-artwork__image { height: auto; max-height: 100%; object-fit: contain; box-shadow: 0 4px 20px #0004; }
.media-artwork__fallback { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 0.9rem; width: 100%; height: 100%; min-height: inherit; padding: 1rem; color: var(--color-text-muted); font-size: 0.875rem; text-align: center; background: radial-gradient(ellipse at 50% 75%, var(--color-primary-soft), transparent 80%); }
.media-artwork__fallback .media-type-icon { width: 42px; height: 42px; opacity: 0.7; }
.media-artwork__badge { position: absolute; bottom: 0.65rem; left: 0.65rem; display: inline-flex; align-items: center; gap: 0.35rem; padding: 0.3rem 0.5rem; border: 1px solid #ffffff30; border-radius: 4px; background: #101810e8; color: #f3f4e9; font-size: 0.75rem; line-height: 1.2; }
.media-artwork__badge .media-type-icon { width: 13px; height: 13px; }
.media-artwork:focus-visible { outline: 2px solid var(--color-primary-ink); outline-offset: 4px; }
@media (hover: hover) and (prefers-reduced-motion: no-preference) {
  a.media-artwork { transition: border-color 160ms ease, box-shadow 160ms ease; }
  a.media-artwork:hover { border-color: var(--color-control-border); box-shadow: var(--shadow-cover); }
}
</style>
