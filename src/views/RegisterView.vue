<script setup>
import { ref } from 'vue'
import { useAuth } from '../composables/useAuth.js'
import { useAuthReturn } from '../router/authReturn.js'
import AuthShell from '../components/AuthShell.vue'
import { emailSignupEnabled, requestSignup } from '../services/signup.js'

const { destination, hasReturn, switchTo } = useAuthReturn()
const { currentUser, isAuthLoading } = useAuth()
const email = ref('')
const errorMessage = ref('')
const acknowledgment = ref('')
const isSubmitting = ref(false)

async function submit() {
  if (isSubmitting.value) return
  isSubmitting.value = true
  errorMessage.value = ''
  acknowledgment.value = ''
  try {
    const result = await requestSignup(email.value)
    acknowledgment.value = result.message
  } catch (error) {
    errorMessage.value = error.code === 'not_found' ? 'Registration is currently unavailable.' : error.message
  } finally {
    isSubmitting.value = false
  }
}
</script>

<template>
  <AuthShell title="Register">
    <p v-if="isAuthLoading" role="status">Checking your session…</p>
    <template v-else-if="currentUser">
      <p>You are logged in as {{ currentUser.email }}.</p>
      <RouterLink class="inline-link" :to="destination">{{ hasReturn ? 'Continue' : 'View Library' }}</RouterLink>
    </template>
    <p v-else-if="!emailSignupEnabled">Registration is currently unavailable.</p>
    <form v-else @submit.prevent="submit">
      <label for="register-email">Email</label>
      <input id="register-email" v-model="email" type="email" autocomplete="email" required :disabled="isSubmitting" :aria-invalid="Boolean(errorMessage)" :aria-describedby="errorMessage ? 'register-error' : undefined" />
      <p v-if="errorMessage" id="register-error" role="alert">{{ errorMessage }}</p>
      <button type="submit" :disabled="isSubmitting">{{ isSubmitting ? 'Requesting link…' : 'Email me a signup link' }}</button>
      <p v-if="acknowledgment" role="status">{{ acknowledgment }}</p>
    </form>
    <p v-if="!currentUser && !isAuthLoading">Have an account? <RouterLink :to="switchTo('/login')">Login</RouterLink></p>
  </AuthShell>
</template>
