<script setup>
import { ref, onMounted } from 'vue'
import { getMediaDetailRoute, getMediaKey } from '../domain/mediaIdentity.js'
import { gameVariant } from '../domain/igdb.js'

defineProps({ matches: { type: Array, required: true } })
defineEmits(['confirm', 'cancel'])

const prompt = ref(null)
onMounted(() => prompt.value?.focus())
</script>

<template>
  <div ref="prompt" class="duplicate-game" tabindex="-1" role="group" aria-label="Possible Library match">
    <p>A similar game is already in your Library. It may be a different variant.</p>
    <ul>
      <li v-for="{ media } in matches" :key="getMediaKey(media)">
        {{ [media.title, media.source === 'igdb' ? 'IGDB' : 'RAWG', gameVariant(media), media.releaseYear].filter(Boolean).join(' · ') }}
        <RouterLink class="inline-link" :to="getMediaDetailRoute(media)">Open existing</RouterLink>
      </li>
    </ul>
    <div class="duplicate-game__actions">
      <button class="library-add-button" type="button" @click="$emit('confirm')">Add separately</button>
      <button class="text-button" type="button" @click="$emit('cancel')">Cancel</button>
    </div>
  </div>
</template>

<style scoped>
.duplicate-game { padding: .65rem; border: 1px solid var(--color-control-border); border-radius: .5rem; overflow-wrap: anywhere; }
.duplicate-game p, .duplicate-game ul { margin: 0 0 .4rem; }
.duplicate-game ul { padding-inline-start: 1.15rem; }
.duplicate-game a { display: inline-flex; min-height: 44px; align-items: center; }
.duplicate-game__actions { display: flex; flex-wrap: wrap; align-items: center; gap: .35rem; }
.duplicate-game__actions button { min-height: 44px; }
</style>
