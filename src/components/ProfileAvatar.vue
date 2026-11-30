<script setup>
import { computed, ref, watch } from 'vue'
import { avatarImage } from '../services/publicProfiles.js'

const props = defineProps({
  name: { type: String, default: '' },
  url: { type: String, default: '' },
})

const failed = ref(false)
const image = computed(() => avatarImage(props.url))
const initials = computed(() => props.name.trim().split(/\s+/u).slice(0, 2)
  .map(word => Array.from(word)[0] ?? '').join('').toUpperCase() || '?')
watch(image, () => { failed.value = false })
</script>

<template>
  <div class="public-profile-avatar" aria-hidden="true">
    <img v-if="image && !failed" :key="image" referrerpolicy="no-referrer" :src="image" alt=""
      decoding="async" @error="failed = true" />
    <span v-else>{{ initials }}</span>
  </div>
</template>

<style scoped>
.public-profile-avatar {
  width: var(--profile-avatar-size, 4rem);
  aspect-ratio: 1;
  flex: none;
  display: grid;
  place-items: center;
  overflow: hidden;
  border-radius: 50%;
  border: 1px solid var(--color-control-border);
  background: var(--color-primary-soft);
  color: var(--color-primary-ink);
  font-size: var(--profile-initials-size, 1.3rem);
  font-weight: 650;
}
.public-profile-avatar img { display: block; width: 100%; height: 100%; object-fit: cover; }
</style>
