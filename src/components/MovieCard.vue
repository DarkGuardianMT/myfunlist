<script setup>
import MediaCard from './MediaCard.vue'

defineProps({
  poster: { type: Boolean, default: false },
  preview: { type: Boolean, default: false },
  rank: { type: Number, default: null },
  movie: {
    type: Object,
    required: true,
  },
})
</script>

<template>
  <MediaCard
    :poster="poster"
    :preview="preview"
    :rank="rank"
    :media="movie"
    :title="movie.title"
    :image="movie.posterImage"
    :image-alt="`Poster for ${movie.title}`"
    :year="movie.releaseYear"
    :description="movie.description"
  >
    <template v-if="$slots.default" #default><slot /></template>
  </MediaCard>
</template>
