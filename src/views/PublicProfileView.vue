<script setup>
import { useRoute } from 'vue-router'
import PublicProfileContent from '../components/PublicProfileContent.vue'
import { getPublicProfile } from '../services/publicProfiles.js'

const route = useRoute()
</script>

<template>
  <PublicProfileContent :key="route.params.username" :load-page="(kind, after) => getPublicProfile(route.params.username, kind, after)" />
</template>
