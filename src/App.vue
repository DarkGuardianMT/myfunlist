<script setup>
import { onMounted } from 'vue'
import { useRoute } from 'vue-router'
import AppHeader from './components/AppHeader.vue'
import LegacyImportOffer from './components/LegacyImportOffer.vue'
import LibraryRemovalNotices from './components/LibraryRemovalNotices.vue'
import { useAuth } from './composables/useAuth.js'

const { bootstrapAuth } = useAuth()
const route = useRoute()
onMounted(bootstrapAuth)

function skipToContent(event) {
  if (route?.name !== 'shared-list') return
  event.preventDefault()
  document.getElementById('main-content')?.focus()
}
</script>

<template>
  <a class="skip-link" href="#main-content" @click="skipToContent">Skip to content</a>
  <AppHeader />
  <main class="page-content" id="main-content" tabindex="-1">
    <LegacyImportOffer />
    <RouterView />
    <LibraryRemovalNotices />
  </main>
</template>
