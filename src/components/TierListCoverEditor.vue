<script setup>
import { computed, onBeforeUnmount, reactive, ref, shallowRef, useId, watchEffect } from 'vue'
import TierDialog from '../../prototypes/tier-lists/TierDialog.vue'
import { TIER_LIST_COVER } from '../domain/tierLists.js'
import { rateLimitMessage } from '../services/apiClient.js'
import { coverCrop, decodeCoverSource, drawCoverCrop,
  encodeCoverCrop, MAX_ORIGINAL_MIB } from '../services/customTierListCover.js'
import TierListCover from './TierListCover.vue'

const props = defineProps({ board: { type: Object, required: true }, updateCover: { type: Function, required: true } })
const emit = defineEmits(['close'])
const descriptionId = useId()
const fileInput = ref(null)
const source = shallowRef(null)
const preview = ref(null)
const phase = ref('')
const error = ref('')
const position = reactive({ horizontal: 50, vertical: 50, zoom: 100 })
const custom = computed(() => props.board.coverMode === 'custom')
const crop = computed(() => source.value ? coverCrop(source.value, position) : null)
const uploading = computed(() => ['Uploading cover…', 'Resetting cover…'].includes(phase.value))
let operation
let drag

watchEffect(() => {
  if (preview.value && crop.value) drawCoverCrop(preview.value, source.value, crop.value)
}, { flush: 'post' })

function releaseSource() {
  source.value?.close()
  source.value = null
  drag = null
}

onBeforeUnmount(() => {
  operation?.abort()
  releaseSource()
})

async function selectFile(event) {
  const input = event.currentTarget
  const file = input.files?.[0]
  input.value = ''
  if (!file || phase.value) return
  const controller = new AbortController()
  operation = controller
  releaseSource()
  error.value = ''
  phase.value = 'Checking image…'
  try {
    const image = await decodeCoverSource(file, controller.signal)
    if (controller.signal.aborted) {
      image.close()
      return
    }
    source.value = image
    Object.assign(position, { horizontal: 50, vertical: 50, zoom: 100 })
  } catch (problem) {
    if (!controller.signal.aborted) error.value = problem.message
  } finally {
    if (!controller.signal.aborted) phase.value = ''
  }
}

function startDrag(event) {
  if (!event.isPrimary || event.button !== 0 || phase.value) return
  const bounds = event.currentTarget.getBoundingClientRect()
  drag = { id: event.pointerId, x: event.clientX, y: event.clientY,
    horizontal: position.horizontal, vertical: position.vertical,
    xScale: crop.value.rangeX ? 100 * crop.value.width / (bounds.width * crop.value.rangeX) : 0,
    yScale: crop.value.rangeY ? 100 * crop.value.height / (bounds.height * crop.value.rangeY) : 0 }
  event.currentTarget.setPointerCapture(event.pointerId)
}

function moveDrag(event) {
  if (!drag || drag.id !== event.pointerId) return
  const clamp = value => Math.max(0, Math.min(100, Math.round(value)))
  position.horizontal = clamp(drag.horizontal - (event.clientX - drag.x) * drag.xScale)
  position.vertical = clamp(drag.vertical - (event.clientY - drag.y) * drag.yScale)
}

function endDrag(event) {
  if (drag?.id === event.pointerId) drag = null
}

function uploadError(problem) {
  if (problem.status === 429) return rateLimitMessage(problem, 'cover changes')
  if (['custom_cover_limit', 'global_cover_capacity', 'cover_storage_unavailable', 'invalid_cover', 'revision_exhausted'].includes(problem.code)) return problem.message
  if (problem.status === 405) return 'Custom cover uploads are disabled. You can still remove your custom cover.'
  if (problem.status === 413) return 'This cover exceeds the upload limit. Choose a simpler image or zoom in.'
  if (problem.status === 409 || problem.status === 404) return 'The saved board changed. Reopen it before editing its cover.'
  if (problem.code === 'invalid_csrf') return 'Your session changed. Try the cover change again.'
  if (problem.status === 403) return 'You do not have access to change this cover.'
  return 'The cover change could not be confirmed. Reopen the board to check its saved cover.'
}

async function submit(reset = false) {
  if (phase.value || (reset ? !custom.value : !props.board.customCoversEnabled || !source.value)) return
  const controller = new AbortController()
  operation = controller
  error.value = ''
  phase.value = reset ? 'Resetting cover…' : 'Preparing cover…'
  try {
    const png = reset ? null : await encodeCoverCrop(source.value, crop.value, controller.signal)
    controller.signal.throwIfAborted()
    if (!reset) phase.value = 'Uploading cover…'
    try {
      await props.updateCover(png, controller.signal)
    } catch (problem) {
      if (!controller.signal.aborted) error.value = uploadError(problem)
    }
  } catch (problem) {
    if (!controller.signal.aborted) error.value = problem.message
  } finally {
    if (!controller.signal.aborted) phase.value = ''
  }
}
</script>

<template>
  <TierDialog :title="board.customCoversEnabled ? 'Edit cover' : 'Remove custom cover'" wide :busy="uploading" @close="emit('close')">
    <p>Custom covers are visible only to you, including on Public and Unlisted lists.</p>
    <p v-if="!board.customCoversEnabled">Custom uploads are paused. Resetting removes this image and returns the board to automatic covers.</p>
    <div class="cover-editor-grid" :class="{ 'cover-editor-cropping': source }">
      <section class="cover-editor-current">
        <h3>Current cover · {{ custom ? 'Custom' : 'Automatic' }}</h3>
        <TierListCover :board-id="board.id" :cover-id="board.coverId">
          <div class="cover-editor-placeholder">Cover preview unavailable</div>
        </TierListCover>
        <div v-if="board.customCoversEnabled" class="cover-editor-file">
          <button type="button" class="tl-button" :disabled="!!phase" :aria-describedby="descriptionId"
            @click="fileInput.click()">{{ custom || source ? 'Replace image' : 'Choose image' }}</button>
          <input ref="fileInput" type="file" accept="image/jpeg,image/png,image/webp,.jpeg,.jpg,.png,.webp"
            hidden @change="selectFile" />
          <p :id="descriptionId" class="tier-muted">Static JPEG, PNG or WebP, up to {{ MAX_ORIGINAL_MIB }} MiB.</p>
        </div>
      </section>
      <section v-if="source" class="cover-editor-preview">
        <h3>Crop preview</h3>
        <canvas ref="preview" :width="TIER_LIST_COVER.width" :height="TIER_LIST_COVER.height" role="img" aria-label="16 by 9 cover crop"
          @pointerdown="startDrag" @pointermove="moveDrag" @pointerup="endDrag"
          @pointercancel="endDrag" @lostpointercapture="endDrag" />
        <p class="tier-muted">Drag the image or use the position controls to frame the cover.</p>
        <div class="cover-editor-sliders">
          <label>Zoom <input v-model.number="position.zoom" type="range" min="100" max="300"
            :aria-valuetext="position.zoom + '%'" :disabled="!!phase" /></label>
          <label>Horizontal position <input v-model.number="position.horizontal" type="range" min="0" max="100"
            :disabled="!!phase || crop.rangeX < 0.01" /></label>
          <label>Vertical position <input v-model.number="position.vertical" type="range" min="0" max="100"
            :disabled="!!phase || crop.rangeY < 0.01" /></label>
        </div>
      </section>
    </div>
    <p v-if="board.customCoversEnabled" class="tier-muted">Use images you have the right to use. Illegal content, sexually explicit material,
      graphic abuse, harassment and other content prohibited by the usage policy are forbidden.</p>
    <p v-if="phase" role="status">{{ phase }}</p>
    <p v-if="error" class="tier-error" role="alert">{{ error }}</p>
    <template #footer>
      <button v-if="custom" class="tl-button" type="button" :disabled="!!phase" @click="submit(true)">Reset to automatic cover</button>
      <button class="tl-button" type="button" :disabled="uploading" @click="emit('close')">Cancel</button>
      <button v-if="board.customCoversEnabled" class="tl-button tl-primary" type="button" :disabled="!source || !!phase" @click="submit()">Save cover</button>
    </template>
  </TierDialog>
</template>

<style scoped>
.cover-editor-grid { display: grid; gap: 1rem; margin-block: 0.75rem; }
.cover-editor-grid section { min-width: 0; }
.cover-editor-grid h3 { margin: 0 0 0.5rem; font-size: var(--text-sm); }
.cover-editor-grid p { margin: 0.4rem 0 0; }
.cover-editor-grid :deep(img),
.cover-editor-placeholder,
.cover-editor-preview canvas { display: block; width: 100%; aspect-ratio: 16 / 9; border-radius: 8px; }
.cover-editor-grid :deep(img) { object-fit: contain; }
.cover-editor-placeholder { display: grid; place-items: center; padding: 0.5rem; text-align: center;
  background: var(--color-surface-soft); color: var(--color-text-muted); }
.cover-editor-grid:not(.cover-editor-cropping) :deep(img),
.cover-editor-grid:not(.cover-editor-cropping) .cover-editor-placeholder { max-width: 24rem; }
.cover-editor-grid:not(.cover-editor-cropping) :deep(.tier-cover-frame) { max-width: 24rem; }
.cover-editor-preview canvas { background: #191d24; touch-action: none; cursor: grab; }
.cover-editor-preview canvas:active { cursor: grabbing; }
.cover-editor-file { margin-top: 0.6rem; }
.cover-editor-file input[hidden] { display: none; }
.cover-editor-sliders { display: grid; margin-top: 0.35rem; }
.cover-editor-sliders label { display: grid; grid-template-columns: minmax(7.5rem, auto) minmax(0, 1fr);
  align-items: center; gap: 0.5rem; font-size: var(--text-sm); }
.cover-editor-sliders input { width: 100%; margin: 0; min-height: 44px; accent-color: var(--color-primary-ink); }
@media (min-width: 680px) { .cover-editor-cropping { grid-template-columns: minmax(0, 1fr) minmax(0, 1.4fr); } }
@media (max-width: 679px) {
  .cover-editor-cropping .cover-editor-current { display: grid; grid-template-columns: minmax(0, 0.8fr) minmax(0, 1fr);
    align-items: start; gap: 0.4rem 0.75rem; }
  .cover-editor-cropping .cover-editor-current h3 { grid-column: 1 / -1; margin: 0; }
  .cover-editor-cropping .cover-editor-file { margin-top: 0; }
}
</style>
