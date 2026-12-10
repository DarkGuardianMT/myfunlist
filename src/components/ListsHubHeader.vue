<script setup>
import { onMounted, ref } from 'vue'

const tierListsEnabled = import.meta.env?.VITE_TIER_LISTS_ENABLED === 'true'
const title = ref(null)

defineProps({ description: { type: String, required: true } })

onMounted(() => title.value.focus({ preventScroll: true }))
</script>

<template>
  <header class="page-intro lists-hub-header">
    <h1 ref="title" tabindex="-1">My Lists</h1>
    <nav v-if="tierListsEnabled" class="lists-hub-tabs" aria-label="List types">
      <RouterLink :to="{ name: 'lists' }">Custom Lists</RouterLink>
      <RouterLink :to="{ name: 'tier-lists' }">Tier Lists</RouterLink>
    </nav>
    <p>{{ description }}</p>
  </header>
</template>
