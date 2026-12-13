<script setup>
import { ref } from 'vue'
import AuthShell from '../components/AuthShell.vue'
import { requestPasswordReset } from '../services/accountRecovery.js'

const email = ref('')
const pending = ref(false)
const message = ref('')
const errorMessage = ref('')

async function submit() {
  if (pending.value) return
  pending.value = true
  errorMessage.value = ''
  try {
    const result = await requestPasswordReset(email.value)
    message.value = result.message
    email.value = ''
  } catch (error) {
    errorMessage.value = error.message
  } finally {
    pending.value = false
  }
}
</script>

<template>
  <AuthShell title="Forgot password" intro="Enter the email address you use for MyFunList.">
    <p v-if="message" role="status">{{ message }}</p>
    <form v-else @submit.prevent="submit">
      <label for="recovery-email">Email</label>
      <input id="recovery-email" v-model="email" type="email" autocomplete="email" required :disabled="pending" />
      <p v-if="errorMessage" role="alert">{{ errorMessage }}</p>
      <button type="submit" :disabled="pending">{{ pending ? 'Requesting…' : 'Request reset link' }}</button>
    </form>
    <p><RouterLink to="/login">Back to login</RouterLink></p>
  </AuthShell>
</template>
