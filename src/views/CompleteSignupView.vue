<script setup>
import { ref } from 'vue'
import AuthShell from '../components/AuthShell.vue'
import { useAccountLink } from '../composables/useAccountLink.js'
import { completeSignup, emailSignupEnabled } from '../services/signup.js'

const token = useAccountLink()
const password = ref('')
const confirmation = ref('')
const submitting = ref(false)
const created = ref(false)
const errorMessage = ref('')

async function submit() {
  if (!token.value || submitting.value) return
  errorMessage.value = ''
  if (password.value !== confirmation.value) {
    errorMessage.value = 'Passwords do not match.'
    return
  }
  submitting.value = true
  try {
    await completeSignup(token.value, password.value)
    created.value = true
    clearCredentials()
  } catch (error) {
    errorMessage.value = error.code === 'not_found' ? 'Registration is currently unavailable.' : error.message
    if (error.code === 'invalid_account_link') clearCredentials()
  } finally {
    submitting.value = false
  }
}

function clearCredentials() {
  token.value = ''
  password.value = ''
  confirmation.value = ''
}
</script>

<template>
  <AuthShell title="Create your account">
    <p v-if="errorMessage" role="alert">{{ errorMessage }}</p>
    <template v-if="created">
      <p role="status">Account created. You can now log in.</p>
      <RouterLink to="/login">Login</RouterLink>
    </template>
    <p v-else-if="!emailSignupEnabled">Registration is currently unavailable.</p>
    <template v-else-if="!token">
      <p v-if="!errorMessage">Open the signup link from your email to continue.</p>
      <RouterLink to="/register">Request a signup link</RouterLink>
    </template>
    <form v-else @submit.prevent="submit">
      <label for="signup-password">Password</label>
      <input id="signup-password" v-model="password" type="password" autocomplete="new-password" minlength="12" maxlength="128"
        required :disabled="submitting" aria-describedby="signup-password-hint" />
      <label for="signup-confirm-password">Confirm password</label>
      <input id="signup-confirm-password" v-model="confirmation" type="password" autocomplete="new-password" minlength="12" maxlength="128"
        required :disabled="submitting" />
      <p id="signup-password-hint" class="form-hint">Use 12 to 128 characters.</p>
      <button type="submit" :disabled="submitting">{{ submitting ? 'Creating account…' : 'Create account' }}</button>
    </form>
  </AuthShell>
</template>
