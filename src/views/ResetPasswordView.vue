<script setup>
import { onScopeDispose, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import AuthShell from '../components/AuthShell.vue'
import { useAccountLink } from '../composables/useAccountLink.js'
import { useAuth } from '../composables/useAuth.js'
import { resetPassword } from '../services/accountRecovery.js'

const route = useRoute()
const router = useRouter()
const token = useAccountLink()
const { currentUser, isAuthLoading, refreshCurrentUser } = useAuth()
const newPassword = ref('')
const confirmation = ref('')
const pending = ref(false)
const errorMessage = ref('')
let active = true
onScopeDispose(() => { active = false })

async function submit() {
  if (!token.value || pending.value) return
  errorMessage.value = ''
  if (newPassword.value !== confirmation.value) {
    errorMessage.value = 'New passwords do not match.'
    return
  }
  const location = route.fullPath
  pending.value = true
  try {
    await resetPassword(token.value, newPassword.value, confirmation.value)
    token.value = ''
    newPassword.value = ''
    confirmation.value = ''
    if (currentUser.value) await refreshCurrentUser()
    if (active && route.fullPath === location) {
      await router.replace({ path: '/login', query: { passwordReset: '1' } })
    }
  } catch (error) {
    errorMessage.value = error.message
    if (error.code === 'invalid_account_link') {
      token.value = ''
      newPassword.value = ''
      confirmation.value = ''
    }
  } finally {
    pending.value = false
  }
}
</script>

<template>
  <AuthShell title="Reset password" intro="Choose a new password for your MyFunList account.">
    <p v-if="errorMessage" role="alert">{{ errorMessage }}</p>
    <template v-if="!token">
      <p v-if="!errorMessage">Open the reset link from your email to continue.</p>
      <p><RouterLink to="/forgot-password">Request a reset link</RouterLink></p>
    </template>
    <p v-else-if="isAuthLoading" role="status">Checking your session…</p>
    <form v-else @submit.prevent="submit">
      <label for="reset-password">New password</label>
      <input id="reset-password" v-model="newPassword" type="password" autocomplete="new-password" minlength="12" maxlength="128" required :disabled="pending" />
      <label for="reset-confirm-password">Confirm new password</label>
      <input id="reset-confirm-password" v-model="confirmation" type="password" autocomplete="new-password" minlength="12" maxlength="128" required :disabled="pending" />
      <p class="form-hint">Use 12 to 128 characters.</p>
      <button type="submit" :disabled="pending">{{ pending ? 'Resetting…' : 'Reset password' }}</button>
    </form>
  </AuthShell>
</template>
