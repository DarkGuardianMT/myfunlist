<script setup>
import { computed, defineAsyncComponent, nextTick, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useAuth } from '../composables/useAuth.js'
import PublicProfileSettings from '../components/PublicProfileSettings.vue'
import EmailVerificationSettings from '../components/EmailVerificationSettings.vue'
import { getProfilePreview } from '../services/publicProfiles.js'
import { accountRecoveryEnabled } from '../services/accountRecovery.js'

const router = useRouter()
const { currentUser, isAuthLoading, logout, changePassword } = useAuth()
const PublicProfileContent = defineAsyncComponent(() => import('../components/PublicProfileContent.vue'))
const previewDraft = ref(null)
const settings = ref(null)
const previewBack = ref(null)
const currentPassword = ref('')
const newPassword = ref('')
const confirmPassword = ref('')
const isSavingPassword = ref(false)
const passwordError = ref('')
const passwordSuccess = ref('')
const logoutError = ref('')
const isLoggingOut = ref(false)

watch(() => currentUser.value?.id, () => {
  previewDraft.value = null
  currentPassword.value = ''
  newPassword.value = ''
  confirmPassword.value = ''
  passwordError.value = ''
  passwordSuccess.value = ''
  logoutError.value = ''
}, { immediate: true })

async function handleLogout() {
  isLoggingOut.value = true
  logoutError.value = ''
  try {
    await logout()
    await router.push('/')
  } catch (error) {
    logoutError.value = error.message
  } finally {
    isLoggingOut.value = false
  }
}

const memberSince = computed(() => {
  const date = new Date(currentUser.value?.createdAt ?? '')
  return Number.isNaN(date.getTime()) ? 'Unavailable' : new Intl.DateTimeFormat(undefined, {
    year: 'numeric', month: 'long', day: 'numeric',
  }).format(date)
})

async function showPreview(draft) {
  previewDraft.value = draft
  await nextTick()
  previewBack.value?.focus()
}

async function closePreview() {
  previewDraft.value = null
  await nextTick()
  settings.value?.focusPreview()
}

async function savePassword() {
  passwordError.value = ''
  passwordSuccess.value = ''
  if (newPassword.value !== confirmPassword.value) {
    passwordError.value = 'New passwords do not match.'
    return
  }
  isSavingPassword.value = true
  const accountId = currentUser.value?.id
  try {
    await changePassword(currentPassword.value, newPassword.value)
    if (currentUser.value?.id !== accountId) return
    currentPassword.value = ''
    newPassword.value = ''
    confirmPassword.value = ''
    passwordSuccess.value = 'Password changed.'
  } catch (error) {
    if (currentUser.value?.id === accountId) {
      passwordError.value = error.fields?.currentPassword || error.fields?.newPassword || error.message
    }
  } finally {
    isSavingPassword.value = false
  }
}
</script>

<template>
  <section class="profile-page" :aria-labelledby="previewDraft ? 'profile-preview-heading' : 'page-title'">
    <header v-show="!previewDraft" class="page-intro"><h1 id="page-title">Profile</h1></header>
    <p v-if="isAuthLoading" role="status">Checking your session…</p>
    <div v-else-if="!currentUser" class="library-empty">
      <p><RouterLink to="/login">Login</RouterLink> or <RouterLink to="/register">register</RouterLink> to view your account.</p>
    </div>
    <template v-else>
      <div v-if="previewDraft" class="profile-preview">
        <div class="profile-preview-toolbar">
          <p id="profile-preview-heading">Private preview · Changes shown here are visible only to you.</p>
          <button ref="previewBack" type="button" class="text-button" @click="closePreview">Back to profile settings</button>
        </div>
        <PublicProfileContent :draft="previewDraft" :load-page="getProfilePreview" />
      </div>
      <div v-show="!previewDraft" class="profile-grid">
        <PublicProfileSettings ref="settings" :key="currentUser.id" @preview="showPreview" />
        <section class="profile-card profile-card--account" aria-labelledby="account-heading">
          <h2 id="account-heading">Account Settings</h2>
          <dl class="profile-details">
            <div><dt>Display name</dt><dd>{{ currentUser.displayName || 'Not set' }}</dd></div>
            <div><dt>Email</dt><dd>{{ currentUser.email }}</dd></div>
            <div><dt>Member since</dt><dd>{{ memberSince }}</dd></div>
          </dl>
          <EmailVerificationSettings v-if="accountRecoveryEnabled" :key="currentUser.id" :account-id="currentUser.id" />
          <h3 class="profile-password-heading">Change password</h3>
          <form @submit.prevent="savePassword">
            <label for="profile-current-password">Current password</label>
            <input id="profile-current-password" v-model="currentPassword" type="password" autocomplete="current-password" required :disabled="isSavingPassword" />
            <label for="profile-new-password">New password</label>
            <input id="profile-new-password" v-model="newPassword" type="password" autocomplete="new-password" minlength="12" maxlength="128" required :disabled="isSavingPassword" />
            <label for="profile-confirm-password">Confirm new password</label>
            <input id="profile-confirm-password" v-model="confirmPassword" type="password" autocomplete="new-password" minlength="12" maxlength="128" required :disabled="isSavingPassword" />
            <p class="form-hint">Use 12 to 128 characters.</p>
            <p v-if="passwordError" role="alert" class="profile-error">{{ passwordError }}</p>
            <p v-if="passwordSuccess" role="status" class="profile-success">{{ passwordSuccess }}</p>
            <button type="submit" :disabled="isSavingPassword">{{ isSavingPassword ? 'Changing…' : 'Change password' }}</button>
          </form>
          <button type="button" class="profile-secondary profile-logout" :disabled="isLoggingOut" @click="handleLogout">
            {{ isLoggingOut ? 'Logging out…' : 'Logout' }}
          </button>
          <p v-if="logoutError" class="profile-error" role="alert">{{ logoutError }}</p>
        </section>
      </div>
    </template>
  </section>
</template>
