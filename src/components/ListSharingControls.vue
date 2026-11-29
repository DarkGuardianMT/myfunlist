<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { getSharingSettings, updateSharingSettings } from '../services/listSharing.js'

const props = defineProps({
  kind: { type: String, required: true },
  listId: { type: String, required: true },
  accountId: { type: String, required: true },
})
const router = useRouter()
const panel = ref(null)
const linkField = ref(null)
const settings = ref(null)
const selected = ref('private')
const busy = ref(false)
const message = ref('')
const error = ref('')
let generation = 0

const visibilityInfo = {
  private: 'Only you can view this list.',
  unlisted: 'Anyone with the link can view this list.',
  public: 'Anyone with the link can view this list. Public lists can appear on future profiles.',
}
const shareUrl = computed(() => {
  if (!settings.value?.shareToken) return ''
  const { href } = router.resolve({
    name: 'shared-list', params: { kind: props.kind }, hash: '#' + settings.value.shareToken,
  })
  return new URL(href, window.location.origin).href
})

watch(() => [props.kind, props.listId, props.accountId], () => {
  generation++
  if (panel.value) panel.value.open = false
  settings.value = null
  selected.value = 'private'
  busy.value = false
  message.value = error.value = ''
}, { flush: 'sync' })
onBeforeUnmount(() => { generation++ })

async function changeSharing(visibility, replaceLink = false) {
  if (busy.value) return
  const version = ++generation
  const isCurrent = () => generation === version
  busy.value = true
  message.value = error.value = ''
  try {
    const result = visibility
      ? await updateSharingSettings(props.kind, props.listId, visibility, replaceLink, isCurrent)
      : await getSharingSettings(props.kind, props.listId, isCurrent)
    if (!isCurrent()) return
    settings.value = result
    selected.value = result.visibility
    if (visibility) message.value = replaceLink ? 'Link replaced. The previous link no longer works.' : 'Sharing settings saved.'
  } catch {
    if (!isCurrent()) return
    settings.value = null
    error.value = 'Could not confirm sharing settings. Reload them to try again.'
  } finally {
    if (isCurrent()) busy.value = false
  }
}

function toggle(event) {
  if (event.target.open && !busy.value) void changeSharing()
}

async function copyLink() {
  if (!shareUrl.value || busy.value) return
  const version = generation
  try {
    await navigator.clipboard.writeText(shareUrl.value)
    if (generation === version) message.value = 'Link copied.'
  } catch {
    if (generation !== version) return
    linkField.value?.select()
    message.value = 'Select and copy the link from the field.'
  }
}
</script>

<template>
  <details ref="panel" class="list-panel list-disclosure sharing-panel" @toggle="toggle">
    <summary>Sharing settings</summary>
    <p v-if="busy && !settings" role="status">Loading sharing settings…</p>
    <div v-else-if="error">
      <p role="alert" class="list-error">{{ error }}</p>
      <button class="text-button" type="button" @click="changeSharing()">Reload sharing settings</button>
    </div>
    <template v-else-if="settings">
      <form class="sharing-form" @submit.prevent="changeSharing(selected)">
        <label>Visibility
          <select v-model="selected" :disabled="busy">
            <option value="private">Private</option>
            <option value="unlisted">Unlisted</option>
            <option value="public">Public</option>
          </select>
        </label>
        <p>{{ visibilityInfo[selected] }}</p>
        <p v-if="selected !== settings.visibility && shareUrl">Changing visibility revokes the current link.</p>
        <button class="text-button" type="submit" :disabled="busy || selected === settings.visibility">Save visibility</button>
      </form>
      <div v-if="shareUrl" class="sharing-link">
        <label>Share link <input ref="linkField" type="text" readonly :value="shareUrl" /></label>
        <div class="list-actions">
          <button class="text-button" type="button" :disabled="busy" @click="copyLink">Copy Link</button>
          <button class="text-button" type="button" :disabled="busy" @click="changeSharing(settings.visibility, true)">Replace link</button>
        </div>
        <p>Replacing the link revokes the old URL. The link shows saved content.</p>
      </div>
      <p role="status" :class="{ 'list-success': message }">{{ message }}</p>
    </template>
  </details>
</template>

<style scoped>
.sharing-panel { margin-bottom: 1rem; }
.sharing-panel p { margin: 0.35rem 0 0; font-size: var(--text-sm); }
.sharing-panel p:empty { margin: 0; }
.sharing-form, .sharing-link { display: grid; gap: 0.45rem; justify-items: start; }
.sharing-link { margin-top: 0.85rem; }
.sharing-panel label { display: grid; gap: 0.35rem; max-width: 100%; width: min(100%, 30rem); }
.sharing-panel :is(select, input) {
  width: 100%; min-width: 0; min-height: 44px; padding: 0.55rem 0.65rem;
  color: var(--color-text); background: var(--color-surface);
  border: 1px solid var(--color-control-border); border-radius: var(--radius-control);
}
</style>
