<script setup>
import { gameVariant } from '../domain/igdb.js'
import IgdbAttribution from '../components/IgdbAttribution.vue'
import { computed, nextTick, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import GuestAuthActions from '../components/GuestAuthActions.vue'
import ListDeleteConfirmation from '../components/ListDeleteConfirmation.vue'
import ListMediaCard from '../components/ListMediaCard.vue'
import ListSharingControls from '../components/ListSharingControls.vue'
import MediaArtwork from '../components/MediaArtwork.vue'
import RawgAttribution from '../components/RawgAttribution.vue'
import TmdbAttribution from '../components/TmdbAttribution.vue'
import { useAuth } from '../composables/useAuth.js'
import { useLibrary } from '../composables/useLibrary.js'
import { useLists } from '../composables/useLists.js'
import { formatListDate } from '../utils/listDisplay.js'
import { useBrowsingReady } from '../router/browsingContext.js'

const route = useRoute()
const router = useRouter()
const { currentUser, isAuthLoading, authError } = useAuth()
const { libraryItems, isLibraryLoaded, isLibraryLoading, libraryError, loadLibrary } = useLibrary()
const {
  selectedList, selectedItems, isDetailLoaded, isDetailLoading, detailError,
  loadList, cancelListDetail, libraryRemovalRevision, updateCustomList, deleteCustomList, addToList, removeFromList,
} = useLists()
const listId = computed(() => String(route.params.id))
const editing = ref(false)
const editTitle = ref('')
const editDescription = ref('')
const isSaving = ref(false)
const isDeleting = ref(false)
const deletion = ref(null)
const isAdding = ref(false)
const busyItemId = ref(null)
const selectedLibraryId = ref('')
const libraryFilter = ref('')
const feedback = ref('')
const feedbackType = ref('status')
const editError = ref('')
const addExpanded = ref(false)
const backLink = ref(null)
const editButton = ref(null)
const deleteButton = ref(null)
const deleteTargetVerified = computed(() => currentUser.value && isDetailLoaded.value && !isDetailLoading.value
  && deletion.value?.id === listId.value && selectedList.value?.id === listId.value)
const deleteBlockedMessage = computed(() => {
  if (deleteTargetVerified.value) return ''
  return detailError.value ? 'This list could not be verified. Cancel and try loading the list again.'
    : 'Refreshing this list before deletion…'
})

const availableItems = computed(() => {
  const included = new Set(selectedItems.value.map((item) => item.userMedia.id))
  return libraryItems.value.filter((item) => !included.has(item.userMedia.id))
})
const matchingLibraryItems = computed(() => {
  const query = libraryFilter.value.trim().toLocaleLowerCase()
  return query ? libraryItems.value.filter((item) =>
    `${item.media.title} ${item.media.mediaType}`.toLocaleLowerCase().includes(query)) : libraryItems.value
})
const filteredItems = computed(() => {
  const availableIds = new Set(availableItems.value.map((item) => item.userMedia.id))
  return matchingLibraryItems.value.filter((item) => availableIds.has(item.userMedia.id))
})
const selectedSources = computed(() => new Set(selectedItems.value.map(item => item.media.source)))
useBrowsingReady('/lists', computed(() => !isDetailLoading.value && !isLibraryLoading.value))

async function loadCurrentList() {
  try { await loadList(listId.value, true) } catch { /* De detailfout toont de oorzaak. */ }
}

async function loadCurrentLibrary() {
  try { await loadLibrary() } catch { /* De bibliotheekfout toont de oorzaak. */ }
}

watch([() => currentUser.value?.id, isAuthLoading, listId], (_context, _previous, onCleanup) => {
  feedback.value = ''
  selectedLibraryId.value = ''
  libraryFilter.value = ''
  editing.value = false
  addExpanded.value = false
  if (currentUser.value && !isAuthLoading.value) {
    const id = listId.value
    onCleanup(() => cancelListDetail(id))
    void loadCurrentList()
    void loadCurrentLibrary()
  }
}, { immediate: true })
watch([currentUser, listId], () => {
  deletion.value = null
  isDeleting.value = false
}, { flush: 'sync' })

watch(libraryRemovalRevision, () => {
  if (currentUser.value && !isAuthLoading.value && !isDetailLoaded.value && !isDetailLoading.value) {
    void loadCurrentList()
  }
})

watch(() => selectedList.value?.id, () => {
  editTitle.value = selectedList.value?.title ?? ''
  editDescription.value = selectedList.value?.description ?? ''
})

watch(editing, (value) => {
  if (!value) nextTick(() => editButton.value?.focus())
})

function showFeedback(message, type = 'status') {
  feedback.value = message
  feedbackType.value = type
}

function toggleEdit() {
  editTitle.value = selectedList.value?.title ?? ''
  editDescription.value = selectedList.value?.description ?? ''
  editError.value = ''
  editing.value = !editing.value
}

async function saveEdit() {
  if (isSaving.value || isDeleting.value) return
  isSaving.value = true
  editError.value = ''
  const accountId = currentUser.value?.id
  try {
    const updated = await updateCustomList(listId.value, {
      title: editTitle.value, description: editDescription.value,
    })
    if (currentUser.value?.id !== accountId) return
    editTitle.value = updated.title
    editDescription.value = updated.description ?? ''
    editing.value = false
    showFeedback('List details saved.')
  } catch (error) {
    if (currentUser.value?.id === accountId) {
      editError.value = error.fields?.title || error.fields?.description || error.fields?.list || error.message
    }
  } finally {
    isSaving.value = false
  }
}

function requestDelete() {
  if (isSaving.value || isDeleting.value || selectedList.value?.id !== listId.value || !currentUser.value) return
  deletion.value = { id: listId.value, title: selectedList.value.title }
}

function closeDelete() {
  deletion.value = null
  nextTick(() => {
    const target = deleteButton.value ?? backLink.value?.$el
    target?.focus({ preventScroll: true })
  })
}

async function removeList() {
  const target = deletion.value
  if (!deleteTargetVerified.value || isDeleting.value || isSaving.value) return
  isDeleting.value = true
  try {
    await deleteCustomList(target.id)
    if (deletion.value === target) await router.push('/lists')
  } catch (error) {
    if (deletion.value === target) showFeedback(error.message, 'alert')
  } finally {
    if (deletion.value === target) {
      isDeleting.value = false
      closeDelete()
    }
  }
}

async function addSelected() {
  if (isAdding.value || !filteredItems.value.some((item) => item.userMedia.id === selectedLibraryId.value)) return
  isAdding.value = true
  feedback.value = ''
  const accountId = currentUser.value?.id
  try {
    const result = await addToList(listId.value, selectedLibraryId.value)
    if (currentUser.value?.id !== accountId) return
    selectedLibraryId.value = ''
    showFeedback(result.added ? 'Added to this list.' : 'This item is already in the list.')
  } catch (error) {
    if (currentUser.value?.id === accountId) showFeedback(error.message, 'alert')
  } finally {
    isAdding.value = false
  }
}

async function removeSelected(item) {
  if (busyItemId.value !== null) return
  busyItemId.value = item.userMedia.id
  feedback.value = ''
  const accountId = currentUser.value?.id
  try {
    await removeFromList(listId.value, item.userMedia.id)
    if (currentUser.value?.id === accountId) showFeedback(`“${item.media.title}” was removed from this list. It remains in your Library.`)
  } catch (error) {
    if (currentUser.value?.id === accountId) showFeedback(error.message, 'alert')
  } finally {
    busyItemId.value = null
  }
}
</script>

<template>
  <div class="list-detail-page">
    <RouterLink ref="backLink" class="inline-link list-back-link" to="/lists">← All lists</RouterLink>
    <p v-if="isAuthLoading" class="library-empty" role="status">Checking your session…</p>
    <div v-else-if="!currentUser" class="library-empty">
      <p>{{ authError || 'Log in or register to view your Custom Lists.' }}</p>
      <GuestAuthActions return-to="/lists" />
    </div>
    <div v-else-if="detailError" class="library-empty" role="alert">
      <p>{{ detailError }}</p>
      <button type="button" class="text-button" @click="loadCurrentList">Try again</button>
    </div>
    <p v-else-if="isDetailLoading || !isDetailLoaded" class="library-empty" role="status">Loading this list…</p>
    <template v-else-if="selectedList">
      <header class="list-detail-header">
        <div class="list-detail-header__copy"><p class="cinematic-eyebrow">Custom List</p>
        <h1>{{ selectedList.title }}</h1>
        <p v-if="selectedList.description" class="list-detail-description">{{ selectedList.description }}</p>
        <p class="list-meta">{{ selectedList.itemCount }} {{ selectedList.itemCount === 1 ? 'item' : 'items' }} · Created {{ formatListDate(selectedList.createdAt) }} · Updated {{ formatListDate(selectedList.updatedAt) }}</p>
        <div class="list-actions">
          <button ref="editButton" type="button" class="text-button" :disabled="isSaving || isDeleting" :aria-expanded="editing" aria-controls="edit-list-panel" @click="toggleEdit">{{ editing ? 'Cancel edit' : 'Edit list' }}</button>
          <button ref="deleteButton" type="button" class="text-button list-delete" aria-haspopup="dialog"
            :disabled="isSaving || isDeleting" @click="requestDelete">Delete list</button>
        </div>
        </div>
        <div v-if="selectedItems.length" class="list-detail-art" aria-label="Artwork from this collection"><MediaArtwork v-for="item in selectedItems.slice(0, 3)" :key="item.userMedia.id" :media="item.media" :linked="false" /></div>
      </header>

      <section v-if="editing" id="edit-list-panel" class="list-panel" aria-labelledby="edit-list-heading">
        <h2 id="edit-list-heading">Edit list</h2>
        <form class="list-form" @submit.prevent="saveEdit">
          <div class="list-form__field">
            <label for="edit-list-title">Title</label>
            <input id="edit-list-title" v-model="editTitle" type="text" required maxlength="120" :disabled="isSaving" />
          </div>
          <div class="list-form__field">
            <label for="edit-list-description">Description (optional)</label>
            <textarea id="edit-list-description" v-model="editDescription" rows="2" maxlength="1000" :disabled="isSaving" />
          </div>
          <p v-if="editError" class="list-error" role="alert">{{ editError }}</p>
          <div class="list-form__actions">
            <button type="submit" :disabled="isSaving">{{ isSaving ? 'Saving…' : 'Save changes' }}</button>
            <button type="button" class="list-form__cancel" :disabled="isSaving" @click="toggleEdit">Cancel</button>
          </div>
        </form>
      </section>

      <ListSharingControls kind="lists" :list-id="listId" :account-id="currentUser.id" />
      <p v-if="feedback" :class="feedbackType === 'alert' ? 'list-error' : 'list-success'" :role="feedbackType">{{ feedback }}</p>

      <details class="list-panel list-add-panel list-disclosure" :open="addExpanded" @toggle="addExpanded = $event.target.open">
        <summary>Add from Library</summary>
        <div v-if="libraryError" role="alert">
          <p class="list-error">Your Library could not be loaded. {{ libraryError }}</p>
          <button type="button" class="text-button" @click="loadCurrentLibrary">Try again</button>
        </div>
        <p v-else-if="isLibraryLoading || !isLibraryLoaded" role="status">Loading your Library…</p>
        <div v-else-if="!libraryItems.length">
          <p>Add media to your Library before adding it to a list.</p>
          <RouterLink class="inline-link" to="/discover">Discover media</RouterLink>
        </div>
        <p v-else-if="!availableItems.length">Every item in your Library is already in this list.</p>
        <form v-else class="list-add-form" @submit.prevent="addSelected">
          <label for="list-library-filter">Find a Library item</label>
          <input id="list-library-filter" v-model="libraryFilter" type="search" placeholder="Filter by title or media type" />
          <label for="list-library-item">Library item</label>
          <select id="list-library-item" v-model="selectedLibraryId" required :disabled="isAdding">
            <option value="">Choose an item</option>
            <option v-for="item in filteredItems" :key="item.userMedia.id" :value="item.userMedia.id">
              {{ item.media.title }} ({{ item.media.mediaType }}){{ item.media.source === 'igdb' ? ' · IGDB ' + gameVariant(item.media) : '' }}
            </option>
          </select>
          <p v-if="!filteredItems.length" class="list-filter-empty" role="status">{{ matchingLibraryItems.length ? 'All matching Library items are already in this list.' : 'No Library items match this filter.' }}</p>
          <button type="submit" :disabled="isAdding || !selectedLibraryId || !filteredItems.some((item) => item.userMedia.id === selectedLibraryId)">{{ isAdding ? 'Adding…' : 'Add to list' }}</button>
        </form>
        <IgdbAttribution v-if="!selectedSources.has('igdb') && filteredItems.some(item => item.media.source === 'igdb')" />
      </details>

      <section aria-labelledby="list-items-heading">
        <h2 id="list-items-heading" class="section-title">List items</h2>
        <div v-if="!selectedItems.length" class="library-empty">
          <p>This list is empty. Add an item from your Library above.</p>
        </div>
        <div v-else class="library-grid collection-grid collection-grid--comfortable list-collection-grid">
          <ListMediaCard v-for="item in selectedItems" :key="item.userMedia.id"
            :item="item" :busy="busyItemId === item.userMedia.id" @remove="removeSelected" />
        </div>
        <TmdbAttribution v-if="selectedSources.has('tmdb')" />
        <RawgAttribution v-if="selectedSources.has('rawg')" />
        <IgdbAttribution v-if="selectedSources.has('igdb')" />
      </section>
    </template>
  </div>
  <ListDeleteConfirmation v-if="deletion" :title="deletion.title" :busy="isDeleting" :blocked-message="deleteBlockedMessage"
    @cancel="closeDelete" @confirm="removeList" />
</template>
