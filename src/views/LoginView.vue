<script setup>
import { ref } from 'vue'
import { useRoute } from 'vue-router'
import { useAuth } from '../composables/useAuth.js'
import { useAuthReturn } from '../router/authReturn.js'
import AuthShell from '../components/AuthShell.vue'
import { accountRecoveryEnabled } from '../services/accountRecovery.js'

const route = useRoute()
const { authenticate, destination, hasReturn, switchTo } = useAuthReturn()
const { login, currentUser, isAuthLoading } = useAuth()
const email = ref('')
const password = ref('')
const errorMessage = ref('')
const isSubmitting = ref(false)

async function submit() {
  if (isSubmitting.value) return
  isSubmitting.value = true
  errorMessage.value = ''
  try {
    await authenticate(login, email.value, password.value)
  } catch (error) {
    errorMessage.value = error.message
  } finally {
    isSubmitting.value = false
  }
}
</script>

<template>
  <AuthShell title="Login" intro="Welcome back. Your next chapter is right where you left it.">
    <p v-if="accountRecoveryEnabled && route.query.passwordReset === '1' && !isAuthLoading" role="status">
      Password reset. {{ currentUser ? 'Log out from Profile to sign in to a different account.' : 'Log in with your new password.' }}
    </p>
    <p v-if="isAuthLoading" role="status">Checking your session…</p>
    <template v-else-if="currentUser">
      <p>You are logged in as {{ currentUser.email }}.</p>
      <RouterLink class="inline-link" :to="destination">{{ hasReturn ? 'Continue' : 'View Library' }}</RouterLink>
    </template>
    <form v-else @submit.prevent="submit">
      <label for="login-email">Email</label>
      <input id="login-email" v-model="email" type="email" autocomplete="email" required :disabled="isSubmitting" :aria-invalid="Boolean(errorMessage)" :aria-describedby="errorMessage ? 'login-error' : undefined" />
      <label for="login-password">Password</label>
      <input id="login-password" v-model="password" type="password" autocomplete="current-password" required :disabled="isSubmitting" :aria-invalid="Boolean(errorMessage)" :aria-describedby="errorMessage ? 'login-error' : undefined" />
      <p v-if="errorMessage" id="login-error" role="alert">{{ errorMessage }}</p>
      <button type="submit" :disabled="isSubmitting">{{ isSubmitting ? 'Logging in…' : 'Login' }}</button>
    </form>
    <p v-if="accountRecoveryEnabled && !currentUser && !isAuthLoading"><RouterLink to="/forgot-password">Forgot password?</RouterLink></p>
    <p v-if="!currentUser && !isAuthLoading">New here? <RouterLink :to="switchTo('/register')">Register</RouterLink></p>
  </AuthShell>
</template>
