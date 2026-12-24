<script setup>
import { computed } from 'vue'
import { calculateLibraryStatistics } from '../domain/libraryStatistics.js'
import { MEDIA_CATEGORIES } from '../domain/mediaPresentation.js'

const props = defineProps({
  items: { type: Array, required: true },
})

const statistics = computed(() => calculateLibraryStatistics(props.items))
</script>

<template>
  <section class="library-statistics" aria-labelledby="library-statistics-title">
    <h2 id="library-statistics-title">Library statistics</h2>
    <div class="library-statistics__content">
      <dl class="library-statistics__metrics">
        <div>
          <dt>Total items</dt>
          <dd>{{ statistics.total }}</dd>
        </div>
        <div>
          <dt>Average rating</dt>
          <dd v-if="statistics.averageRating === null" class="library-statistics__unrated">No ratings yet</dd>
          <dd v-else>
            {{ statistics.averageRating.toFixed(1) }} <span class="library-statistics__scale">/ 10</span>
            <span class="library-statistics__rated">{{ statistics.ratedCount }} rated</span>
          </dd>
        </div>
      </dl>

      <template v-if="statistics.total">
        <div class="library-statistics__breakdown">
          <h3>Media types</h3>
          <dl>
            <div v-for="{ id, label } in MEDIA_CATEGORIES" :key="id">
              <dt>{{ label }}</dt>
              <dd>{{ statistics.mediaCounts[id] }}</dd>
            </div>
          </dl>
        </div>
        <div class="library-statistics__breakdown">
          <h3>Statuses</h3>
          <dl>
            <div v-for="{ status, label, count } in statistics.statusBreakdown" :key="status">
              <dt>{{ label }}</dt>
              <dd>{{ count }}</dd>
            </div>
          </dl>
        </div>
      </template>
    </div>
  </section>
</template>

<style scoped>
.library-statistics {
  padding: clamp(1rem, 3vw, 1.5rem);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-card);
  background: var(--color-surface);
  box-shadow: var(--shadow-card);
}
.library-statistics h2 {
  margin: 0 0 0.875rem;
  font-size: 1rem;
}
.library-statistics__content {
  display: flex;
  flex-wrap: wrap;
  gap: 1rem 1.5rem;
}
.library-statistics dl,
.library-statistics dd {
  margin: 0;
  font-variant-numeric: tabular-nums;
}
.library-statistics dt {
  color: var(--color-text-muted);
}
.library-statistics__metrics {
  flex: 1 1 13rem;
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.75rem;
  max-width: 18rem;
  font-size: 0.8125rem;
}
.library-statistics__metrics dd {
  margin-top: 0.125rem;
  color: var(--color-primary-ink);
  font-size: 1.5rem;
  font-weight: 600;
  line-height: 1.25;
}
.library-statistics__scale,
.library-statistics__rated,
.library-statistics__metrics .library-statistics__unrated {
  color: var(--color-text-muted);
  font-size: 0.8125rem;
  font-weight: 400;
}
.library-statistics__rated {
  display: block;
  margin-top: 0.25rem;
}
.library-statistics__breakdown {
  flex: 1 1 16rem;
  min-width: 0;
  padding-inline-start: 1.5rem;
  border-inline-start: 1px solid var(--color-border);
}
.library-statistics__breakdown h3 {
  margin: 0 0 0.375rem;
  font-size: 0.8125rem;
  font-weight: 600;
}
.library-statistics__breakdown dl {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.25rem 1rem;
  font-size: 0.8125rem;
}
.library-statistics__breakdown dl > div {
  display: flex;
  justify-content: space-between;
  gap: 0.375rem;
}
.library-statistics__breakdown dd {
  font-weight: 600;
}
@media (max-width: 900px) {
  .library-statistics__content {
    display: grid;
  }
  .library-statistics__breakdown {
    padding: 0.75rem 0 0;
    border-inline-start: 0;
    border-top: 1px solid var(--color-border);
  }
}
</style>
