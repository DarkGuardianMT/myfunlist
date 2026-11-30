<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useAuth } from '../composables/useAuth.js'
import { avatarImage, checkUsername, getProfileSettings, normalizeUsername } from '../services/publicProfiles.js'
import ProfileAvatar from './ProfileAvatar.vue'

const emit = defineEmits(['preview'])
const router = useRouter()
const { updateProfile } = useAuth()
const form = reactive({ displayName: '', username: '', biography: '', avatarUrl: '', visibility: 'private' })
const saved = ref(null)
const loading = ref(true)
const saving = ref(false)
const checking = ref(false)
const availability = ref('')
const errors = ref({})
const loadError = ref('')
const feedback = ref('')
const copyMessage = ref('')
const previewButton = ref(null)
const linkField = ref(null)
let active = true

const username = computed(() => normalizeUsername(form.username))
const avatar = computed(() => avatarImage(form.avatarUrl))
const biographyLength = computed(() => Array.from(form.biography).length)
const validLink = computed(() => {
  const path = username.value && router.resolve({ name: 'public-profile', params: { username: username.value } }).href
  return path ? new URL(path, window.location.origin).href : ''
})
const canCopy = computed(() => saved.value?.visibility === 'public' && form.visibility === 'public'
  && username.value && saved.value.username === username.value)

watch(() => form.username, () => { availability.value = ''; copyMessage.value = '' }, { flush: 'sync' })
watch(() => form.visibility, () => { copyMessage.value = '' })
onMounted(load)
onBeforeUnmount(() => { active = false })
defineExpose({ focusPreview: () => previewButton.value?.focus() })

function populate({ user, publicProfile }) {
  saved.value = publicProfile
  Object.assign(form, {
    displayName: user.displayName ?? '',
    username: publicProfile.username ?? '',
    biography: publicProfile.biography ?? '',
    avatarUrl: publicProfile.avatarUrl ?? '',
    visibility: publicProfile.visibility,
  })
}

async function load() {
  loading.value = true
  loadError.value = ''
  try {
    const response = await getProfileSettings()
    if (active) populate(response)
  } catch {
    if (active) loadError.value = 'Could not load your public profile settings.'
  } finally {
    loading.value = false
  }
}

async function checkAvailability() {
  const entered = form.username
  checking.value = true
  availability.value = ''
  try {
    const result = await checkUsername(entered)
    if (active && form.username === entered) {
      availability.value = result.available ? `@${result.username} is available.` : 'This username is already in use.'
    }
  } catch (error) {
    if (active && form.username === entered) availability.value = error.fields?.username || error.message
  } finally {
    checking.value = false
  }
}

async function save() {
  errors.value = {}
  feedback.value = ''
  copyMessage.value = ''
  if (biographyLength.value > 500) {
    errors.value = { biography: 'Use up to 500 characters of plain text.' }
    await focusError()
    return
  }
  saving.value = true
  try {
    const result = await updateProfile({
      displayName: form.displayName || null, username: form.username || null, biography: form.biography || null,
      avatarUrl: form.avatarUrl || null, visibility: form.visibility,
    })
    if (active) {
      populate(result)
      availability.value = ''
      feedback.value = 'Profile saved.'
    }
  } catch (error) {
    if (active) errors.value = error.fields ?? { form: error.message }
  } finally {
    saving.value = false
  }
  if (active) await focusError()
}

async function focusError() {
  await nextTick()
  const first = Object.keys(errors.value)[0]
  if (first && first !== 'form') document.getElementById(`profile-${first}`)?.focus()
}

async function copyLink() {
  if (!canCopy.value) return
  try {
    await navigator.clipboard.writeText(validLink.value)
    if (active) copyMessage.value = 'Profile link copied.'
  } catch {
    linkField.value?.select()
    if (active) copyMessage.value = 'Copy the selected link to share it.'
  }
}

function preview() {
  emit('preview', {
    displayName: form.displayName.trim(), username: username.value, avatarUrl: avatar.value, biography: form.biography,
  })
}
</script>

<template>
  <section class="profile-card profile-card--public" aria-labelledby="public-settings-heading">
    <h2 id="public-settings-heading">Public Profile</h2>
    <p v-if="loading" role="status">Loading profile settings…</p>
    <div v-else-if="loadError">
      <p class="profile-error" role="alert">{{ loadError }}</p>
      <button type="button" class="profile-secondary" @click="load">Retry</button>
    </div>
    <form v-else novalidate @submit.prevent="save">
      <fieldset class="profile-fields" :disabled="saving">
        <div class="profile-avatar-field">
          <ProfileAvatar :name="form.displayName || username" :url="avatar" />
          <div class="profile-field">
            <label for="profile-avatarUrl">Avatar URL</label>
            <input id="profile-avatarUrl" v-model="form.avatarUrl" type="url" inputmode="url" autocomplete="off"
              :aria-invalid="Boolean(errors.avatarUrl)" aria-describedby="avatar-hint avatar-error" />
            <p id="avatar-hint" class="form-hint">Optional HTTPS image URL.</p>
            <p v-if="errors.avatarUrl" id="avatar-error" class="profile-error" role="alert">{{ errors.avatarUrl }}</p>
          </div>
        </div>

        <div class="profile-field">
          <label for="profile-displayName">Display name</label>
          <input id="profile-displayName" v-model="form.displayName" autocomplete="nickname"
            :aria-invalid="Boolean(errors.displayName)" aria-describedby="display-name-hint display-name-error" />
          <p id="display-name-hint" class="form-hint">Optional. Up to 80 characters.</p>
          <p v-if="errors.displayName" id="display-name-error" class="profile-error" role="alert">{{ errors.displayName }}</p>
        </div>

        <div class="profile-field">
          <label for="profile-username">Username</label>
          <div class="profile-username-input">
            <input id="profile-username" v-model="form.username" autocomplete="off" autocapitalize="none" spellcheck="false"
              :aria-invalid="Boolean(errors.username)" aria-describedby="username-hint username-error" />
            <button type="button" class="profile-secondary" :disabled="!form.username || checking" @click="checkAvailability">
              {{ checking ? 'Checking…' : 'Check availability' }}
            </button>
          </div>
          <p id="username-hint" class="form-hint">Use 3 to 30 letters, numbers, or underscores. Usernames are saved in lowercase.</p>
          <p v-if="availability" class="profile-availability" role="status">{{ availability }}</p>
          <p v-if="errors.username" id="username-error" class="profile-error" role="alert">{{ errors.username }}</p>
        </div>

        <div class="profile-field">
          <label for="profile-biography">Biography</label>
          <textarea id="profile-biography" v-model="form.biography" rows="4"
            :aria-invalid="biographyLength > 500 || Boolean(errors.biography)" aria-describedby="biography-count biography-error" />
          <p id="biography-count" class="form-hint" :class="{ 'profile-count-limit': biographyLength > 500 }">{{ biographyLength }} / 500 characters</p>
          <p v-if="errors.biography" id="biography-error" class="profile-error" role="alert">{{ errors.biography }}</p>
        </div>

        <div class="profile-field">
          <label for="profile-visibility">Profile visibility</label>
          <select id="profile-visibility" v-model="form.visibility"
            :aria-invalid="Boolean(errors.visibility)" aria-describedby="visibility-hint visibility-error">
            <option value="private">Private</option>
            <option value="public">Public</option>
          </select>
          <p id="visibility-hint" class="form-hint">Public profiles show Public lists. Private and Unlisted lists stay hidden. Existing sharing links work independently.</p>
          <p v-if="errors.visibility" id="visibility-error" class="profile-error" role="alert">{{ errors.visibility }}</p>
        </div>
      </fieldset>

      <div v-if="validLink" class="profile-field">
        <label for="profile-link">Profile URL</label>
        <input id="profile-link" ref="linkField" :value="validLink" type="text" readonly />
        <p v-if="!canCopy" class="form-hint">Save a Public profile to copy its link.</p>
      </div>
      <div class="profile-form-actions">
        <button type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save profile changes' }}</button>
        <button ref="previewButton" class="profile-secondary" type="button" :disabled="saving" @click="preview">Preview Profile</button>
        <button class="profile-secondary" type="button" :disabled="saving || !canCopy" @click="copyLink">Copy Profile Link</button>
      </div>
      <p v-if="errors.form" class="profile-error" role="alert">{{ errors.form }}</p>
      <p v-if="feedback" class="profile-success" role="status">{{ feedback }}</p>
      <p v-if="copyMessage" class="profile-success" role="status">{{ copyMessage }}</p>
    </form>
  </section>
</template>
