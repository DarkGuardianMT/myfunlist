<script setup>
import { resourceErrorMessage } from '../services/apiClient.js'
import { computed, onScopeDispose, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import GuestAuthActions from './GuestAuthActions.vue'
import GameDuplicatePrompt from './GameDuplicatePrompt.vue'
import LibraryAddButton from './LibraryAddButton.vue'
import LibraryItemControls from './LibraryItemControls.vue'
import { useAuth } from '../composables/useAuth.js'
import { useLibrary } from '../composables/useLibrary.js'
import { getMediaDetailPath, getMediaKey, isSupportedMediaIdentity } from '../domain/mediaIdentity.js'
import { possibleGameMatches } from '../domain/gameDuplicates.js'

const props = defineProps({ media: { type: Object, required: true } })
const { currentUser, isAuthLoading } = useAuth()
const {
  libraryItems, displayLibraryItems, isLibraryLoaded, isLibraryLoading, libraryError, loadLibrary,
  addLibraryItem, updateLibraryStatus, updateLibraryRating, scheduleLibraryRemoval, isLibraryRemovalPending,
} = useLibrary()
const mediaKey = computed(() => getMediaKey(props.media))
const libraryItem = computed(() => libraryItems.value.find((item) => item.userMedia.mediaKey === mediaKey.value))
const busy = ref(false)
const duplicateMatches = ref([])
const feedback = ref('')
const feedbackType = ref('status')
let contextVersion = 0

// Ook bij snel uitloggen en opnieuw inloggen met hetzelfde account vervalt oude lokale feedback.
watch([currentUser, isAuthLoading, mediaKey], () => {
  contextVersion++
  busy.value = false
  duplicateMatches.value = []
  feedback.value = ''
}, { flush: 'sync' })
onScopeDispose(() => { contextVersion++ })

watch([currentUser, isAuthLoading], () => {
  if (currentUser.value && !isAuthLoading.value) retryLibrary()
}, { immediate: true })

async function retryLibrary() {
  if (!currentUser.value || isAuthLoading.value || isLibraryLoading.value) return
  try { await loadLibrary() } catch { /* De fout blijft beperkt tot de Library-bediening. */ }
}

async function mutate(action, failureMessage, restoreControl = () => {}) {
  if (busy.value || isLibraryRemovalPending(mediaKey.value) || !currentUser.value || isAuthLoading.value || !isLibraryLoaded.value || libraryError.value) return
  const version = contextVersion
  busy.value = true
  feedback.value = ''
  try {
    const message = await action()
    if (version !== contextVersion) return
    feedbackType.value = 'status'
    feedback.value = message || ''
  } catch (error) {
    if (version !== contextVersion) return
    restoreControl()
    feedbackType.value = 'alert'
    feedback.value = resourceErrorMessage(error, failureMessage)
  } finally {
    if (version === contextVersion) busy.value = false
  }
}

function add(confirmed = false) {
  if (libraryItem.value || !isSupportedMediaIdentity(props.media) || busy.value || !isLibraryLoaded.value || libraryError.value
    || !currentUser.value || isAuthLoading.value || props.media.source === 'igdb' && currentUser.value.igdbPilot !== true) return
  if (!confirmed) {
    const matches = possibleGameMatches(props.media, displayLibraryItems.value)
    if (matches.length) { duplicateMatches.value = matches; return }
  }
  duplicateMatches.value = []
  const { source, mediaType, sourceId } = props.media
  const version = contextVersion
  return mutate(async () => {
    const result = await addLibraryItem({ source, mediaType, sourceId }, () => version === contextVersion)
    return result.added ? 'Added to Library.' : 'Already in your Library.'
  }, 'This item could not be added to your Library. Please try again.')
}

function changeStatus(item, event) {
  const control = event.target
  const value = control.value
  return mutate(async () => {
    if (!await updateLibraryStatus(item.userMedia.mediaKey, value)) throw new Error('Missing Library item')
  }, 'The Library status could not be updated. Please try again.', () => {
    control.value = libraryItem.value?.userMedia.status ?? item.userMedia.status
  })
}

function changeRating(item, event) {
  const control = event.target
  const value = control.value === '' ? null : Number(control.value)
  return mutate(async () => {
    if (!await updateLibraryRating(item.userMedia.mediaKey, value)) throw new Error('Missing Library item')
  }, 'The personal rating could not be updated. Please try again.', () => {
    control.value = libraryItem.value?.userMedia.rating ?? ''
  })
}

function remove(item) {
  if (busy.value || isLibraryRemovalPending(mediaKey.value)) return
  feedback.value = ''
  scheduleLibraryRemoval(item.userMedia.mediaKey, { expectedId: item.userMedia.id })
}
</script>

<template>
  <section class="media-detail-library" aria-labelledby="media-library-title" :aria-busy="busy || isAuthLoading || isLibraryLoading">
    <h2 id="media-library-title">Library</h2>
    <p v-if="isAuthLoading" role="status">Checking your session…</p>
    <GuestAuthActions v-else-if="!currentUser" :return-to="getMediaDetailPath(media)" login-label="Log in to add to Library" />
    <p v-else-if="isLibraryLoading || (!isLibraryLoaded && !libraryError)" role="status">Loading your Library…</p>
    <div v-else-if="libraryError" role="alert">
      <p>Your Library is unavailable. Please try again.</p>
      <button class="text-button" type="button" @click="retryLibrary">Retry Library</button>
    </div>
    <LibraryItemControls
      v-else-if="libraryItem"
      :item="libraryItem"
      :busy="busy || isLibraryRemovalPending(mediaKey)"
      @status-change="changeStatus"
      @rating-change="changeRating"
      @remove="remove"
    />
    <p v-else-if="media.source === 'igdb' && currentUser.igdbPilot !== true">Adding IGDB games is unavailable.</p>
    <GameDuplicatePrompt v-else-if="duplicateMatches.length" :matches="duplicateMatches"
      @confirm="add(true)" @cancel="duplicateMatches = []" />
    <LibraryAddButton
      v-else
      :media="media"
      :is-library-loaded="isLibraryLoaded"
      :is-added="false"
      :is-adding="busy"
      :has-identity="isSupportedMediaIdentity(media)"
      @add="add()"
    />
    <p v-if="feedback" class="library-feedback" :class="{ 'library-feedback--error': feedbackType === 'alert' }" :role="feedbackType">
      {{ feedback }}
    </p>
  </section>
</template>

<style scoped>
.media-detail-library { min-width: 0; overflow-wrap: anywhere; }
.media-detail-library h2 { margin: 0 0 0.75rem; font-size: 1.1rem; }
.media-detail-library :deep(button), .media-detail-library :deep(select), .media-detail-library a { min-height: 44px; min-width: 44px; max-width: 100%; }
.media-detail-library :deep(select) { font-size: 1rem; }
.media-detail-library :deep(.remove-button) { justify-self: start; width: fit-content; border-color: transparent; background: transparent; font-weight: 600; text-decoration: underline; text-underline-offset: 0.2em; }
.media-detail-library :deep(.remove-button:hover:not(:disabled)) { background: var(--color-danger-soft); }
.media-detail-library .text-button { padding: 0.65rem 0.85rem; border: 1px solid var(--color-control-border); border-radius: 0.5rem; text-decoration: none; }
.media-detail-library .library-feedback { margin: 0.75rem 0 0; }
</style>
