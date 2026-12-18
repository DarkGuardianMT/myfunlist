<script setup>
import { computed } from 'vue'

const props = defineProps({
  collection: { type: Object, default: null },
  preview: { type: Boolean, default: false },
})
const dateFormat = new Intl.DateTimeFormat('en', { dateStyle: 'medium', timeZone: 'Europe/Amsterdam' })
const checkedOn = computed(() => props.collection && dateFormat.format(new Date(props.collection.checkedAt)))
</script>

<template>
  <div class="cinema-heading">
    <div>
      <h2 :id="preview ? 'cinema-preview-title' : 'cinema-list-title'" :tabindex="preview ? undefined : -1">
        In cinemas in the Netherlands
      </h2>
      <p v-if="collection" class="cinema-heading__meta">
        By TMDB popularity · Checked <time :datetime="collection.checkedAt">{{ checkedOn }}</time>
        <template v-if="collection.stale"> · Update delayed</template>
      </p>
    </div>
    <RouterLink v-if="preview" class="inline-link cinema-heading__link" to="/discover?type=movie">
      See all <span aria-hidden="true">→</span>
    </RouterLink>
    <div v-else-if="collection" class="cinema-heading__details">
      <span>{{ collection.items.length }} {{ collection.items.length === 1 ? 'movie' : 'movies' }}</span>
      <a class="inline-link cinema-heading__link" href="https://developer.themoviedb.org/reference/movie-now-playing-list" target="_blank" rel="noopener noreferrer">Source</a>
    </div>
  </div>
</template>

<style scoped>
.cinema-heading { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0 1rem; }
.cinema-heading h2 { margin: 0; font: 700 clamp(1.4rem, 2.5vw, 2rem)/1.2 var(--font-display); }
.cinema-heading__meta, .cinema-heading__details { color: var(--color-text-muted); font-size: 0.875rem; }
.cinema-heading__meta { margin: 0.35rem 0 0; }
.cinema-heading__details, .cinema-heading__link { display: flex; align-items: center; gap: 0.5rem; }
.cinema-heading__link { min-height: 44px; }
</style>
