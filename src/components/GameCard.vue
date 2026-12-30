<script setup>
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import { gameRelations, gameSourceLabel, gameVariant } from '../domain/igdb.js'
import { getMediaDetailRoute } from '../domain/mediaIdentity.js'
import MediaArtwork from './MediaArtwork.vue'

const props = defineProps({
  poster: { type: Boolean, default: false },
  game: {
    type: Object,
    required: true,
  },
})

const detailRoute = computed(() => getMediaDetailRoute(props.game))
const platforms = computed(() => props.game.platforms || [])
const source = computed(() => gameSourceLabel(props.game))
const variant = computed(() => gameVariant(props.game))
const relation = computed(() => gameRelations(props.game))
const platformSummary = computed(() => {
  const values = platforms.value
  if (!values.length) return 'Platforms unknown'

  const firstPlatforms = values.slice(0, 3).join(', ')
  return values.length > 3 ? `${firstPlatforms} +${values.length - 3} more` : firstPlatforms
})
</script>

<template>
  <article class="game-card" :data-source="game.source">
    <MediaArtwork class="game-card__image" :media="game" />
    <div class="game-card__details">
      <h3>
        <RouterLink v-if="detailRoute" class="media-card-title-link" :to="detailRoute">{{ game.title }}</RouterLink>
        <template v-else>{{ game.title }}</template>
      </h3>
      <p><template v-if="source"><span class="game-card__source">{{ source }}</span> · </template>{{ game.releaseYear || 'Release year unknown' }}</p>
      <p v-if="variant">{{ variant }}</p>
      <p v-if="relation">{{ relation }}</p>
      <p :title="platforms.join(', ')">{{ platformSummary }}</p>
    </div>
    <div v-if="$slots.default" class="game-card__actions">
      <slot />
    </div>
  </article>
</template>

<style scoped>
.game-card { display: flex; flex-direction: column; min-width: 0; overflow: visible; border: 0; border-radius: 0; background: transparent; box-shadow: none; }
.game-card__details { padding: 0.9rem 0 0.5rem; }
.game-card h3 { font: 650 1rem/1.4 var(--font-body); letter-spacing: -0.015em; min-height: 2.8em; }
.game-card h3 a { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.game-card p { font-size: 0.8125rem; }
.game-card__source { font-weight: 650; color: var(--color-text); }
.game-card__actions { margin-top: auto; padding: 0.5rem 0 0; }
.game-card:hover { transform: none; }
</style>
