<script setup>
import { computed, nextTick, ref } from 'vue'
import { CUSTOM_MEDIA_SOURCE, CUSTOM_MEDIA_TITLE_LIMIT, CUSTOM_MEDIA_TYPES, CUSTOM_COVER_LIMIT,
  customCover, validateCustomMedia } from '../domain/tierListCustomMedia.js'
import MediaArtwork from './MediaArtwork.vue'

const props = defineProps({
  allowedTypes: { type: Array, required: true },
  item: Object,
  disabled: Boolean,
  submitMedia: { type: Function, required: true },
})
const empty = () => ({ title: '', mediaType: '', year: '', artworkImage: '' })
const fields = ref(props.item ? { ...props.item, year: String(props.item.year ?? ''), artworkImage: props.item.artworkImage ?? '' } : empty())
const previewUrl = ref(customCover(fields.value.artworkImage))
const preview = computed(() => ({
  source: CUSTOM_MEDIA_SOURCE, title: fields.value.title.trim() || 'custom media',
  mediaType: fields.value.mediaType, artworkImage: previewUrl.value,
}))
const attempted = ref(false)
const submitError = ref('')
const form = ref(null)
const validation = computed(() => validateCustomMedia(fields.value, props.allowedTypes))
const errors = computed(() => attempted.value ? validation.value.errors : {})
const typeDescription = computed(() => [
  errors.value.mediaType && 'tier-custom-type-error',
  props.allowedTypes.includes('book') && 'tier-custom-type-hint',
].filter(Boolean).join(' ') || undefined)

function submit() {
  if (props.disabled) return
  attempted.value = true
  submitError.value = ''
  const firstError = Object.keys(errors.value)[0]
  if (firstError) {
    nextTick(() => form.value?.elements.namedItem(firstError)?.focus())
    return
  }
  const { media } = validation.value
  if (!props.submitMedia(props.item ? { ...media, sourceId: props.item.sourceId } : media)) {
    submitError.value = 'We couldn’t update this draft. Try again.'
    return
  }
  if (!props.item) {
    fields.value = empty()
    previewUrl.value = null
    attempted.value = false
    form.value?.elements.namedItem('title')?.focus()
  }
}
</script>

<template>
  <form ref="form" class="tier-custom-form" novalidate @submit.prevent="submit">
    <div class="tier-form">
      <label for="tier-custom-title">Title
        <input id="tier-custom-title" v-model="fields.title" name="title" required
          :maxlength="CUSTOM_MEDIA_TITLE_LIMIT * 2" :aria-invalid="!!errors.title" :aria-describedby="errors.title ? 'tier-custom-title-error' : undefined" />
      </label>
      <p v-if="errors.title" id="tier-custom-title-error" class="tier-error">{{ errors.title }}</p>
      <div class="tier-custom-fields">
        <div>
          <label for="tier-custom-type">Media type
            <select id="tier-custom-type" v-model="fields.mediaType" name="mediaType" required
              :aria-invalid="!!errors.mediaType" :aria-describedby="typeDescription">
              <option value="" disabled>Select a type</option>
              <option v-for="(label, type) in CUSTOM_MEDIA_TYPES" :key="type" :value="type" :disabled="!allowedTypes.includes(type)">{{ label }}</option>
            </select>
          </label>
          <p v-if="allowedTypes.includes('book')" id="tier-custom-type-hint" class="tier-picker-message">For web novels, choose Book.</p>
          <p v-if="errors.mediaType" id="tier-custom-type-error" class="tier-error">{{ errors.mediaType }}</p>
        </div>
        <div>
          <label for="tier-custom-year">Year (optional)
            <input id="tier-custom-year" v-model="fields.year" name="year" inputmode="numeric"
              :aria-invalid="!!errors.year" :aria-describedby="errors.year ? 'tier-custom-year-error' : undefined" />
          </label>
          <p v-if="errors.year" id="tier-custom-year-error" class="tier-error">{{ errors.year }}</p>
        </div>
      </div>
      <label for="tier-custom-cover">Cover image HTTPS URL (optional)
        <input id="tier-custom-cover" v-model.trim="fields.artworkImage" name="artworkImage" type="url" :maxlength="CUSTOM_COVER_LIMIT"
          :aria-invalid="!!errors.artworkImage" :aria-describedby="errors.artworkImage ? 'tier-custom-cover-error' : undefined"
          @input="previewUrl = null" @change="previewUrl = customCover($event.target.value.trim())" />
      </label>
      <p v-if="errors.artworkImage" id="tier-custom-cover-error" class="tier-error">{{ errors.artworkImage }}</p>
      <p v-if="submitError" class="tier-error" role="alert">{{ submitError }}</p>
      <button class="tl-button tl-primary tier-custom-submit" type="submit" :disabled="disabled">
        {{ item ? 'Apply changes' : 'Add to Unranked' }}
      </button>
    </div>
    <figure class="tier-custom-preview">
      <figcaption>Cover preview</figcaption>
      <MediaArtwork :media="preview" :linked="false" no-referrer fallback-label="No cover" />
    </figure>
  </form>
</template>

<style scoped>
.tier-custom-form { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: start; gap: 1rem; }
.tier-custom-fields { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 0.85fr); gap: 0.55rem; }
.tier-custom-form p { margin: 0.3rem 0 0; }
.tier-custom-submit { justify-self: start; }
.tier-custom-preview { width: clamp(5rem, 20vw, 8rem); margin: 0; }
.tier-custom-preview figcaption { margin-bottom: 0.35rem; font-size: var(--text-xs); font-weight: 650; }
.tier-custom-preview :deep(.media-artwork__fallback) { padding: 0.3rem; gap: 0.3rem; }
.tier-custom-preview :deep(.media-artwork__fallback .media-type-icon) { width: 1.65rem; height: 1.65rem; }
@media (max-width: 480px) {
  .tier-custom-form { gap: 0.65rem; }
  .tier-custom-fields { grid-template-columns: minmax(0, 1fr); }
}
</style>
