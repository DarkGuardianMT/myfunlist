<script setup>
import { ref } from 'vue'
import AuthShell from '../components/AuthShell.vue'
import { useAccountLink } from '../composables/useAccountLink.js'
import { useAuth } from '../composables/useAuth.js'
import { confirmEmailVerification } from '../services/accountRecovery.js'

const token = useAccountLink()
const { currentUser, isAuthLoading } = useAuth()
const pending = ref(false)
const confirmed = ref(false)
const errorMessage = ref('')

async function submit() {
  const accountId = currentUser.value?.id
  if (!token.value || !accountId || pending.value) return
  pending.value = true
  errorMessage.value = ''
  try {
    await confirmEmailVerification(accountId, token.value)
    if (currentUser.value?.id !== accountId) return
    token.value = ''
    confirmed.value = true
  } catch (error) {
    if (currentUser.value?.id === accountId) errorMessage.value = error.message
  } finally {
    pending.value = false
  }
}
</script>

<template>
  <AuthShell title="Verify email" intro="Confirm the email address for your MyFunList account.">
    <p v-if="errorMessage" role="alert">{{ errorMessage }}</p>
    <template v-if="confirmed">
      <p role="status">Email verified. You can now use this address to reset your password.</p>
      <p><RouterLink to="/profile">Back to Profile</RouterLink></p>
    </template>
    <template v-else-if="!token">
      <p>Open the verification link from your email to continue.</p>
      <p><RouterLink to="/profile">Back to Profile</RouterLink></p>
    </template>
    <p v-else-if="isAuthLoading" role="status">Checking your session…</p>
    <template v-else-if="!currentUser">
      <p>Sign in to the account that requested verification, then reopen the link from your email.</p>
      <p><RouterLink to="/login">Login</RouterLink></p>
    </template>
    <form v-else @submit.prevent="submit">
      <p>Signed in as {{ currentUser.email }}.</p>
      <button type="submit" :disabled="pending">{{ pending ? 'Verifying…' : 'Verify email' }}</button>
      <p><RouterLink to="/profile">Back to Profile</RouterLink></p>
    </form>
  </AuthShell>
</template>
