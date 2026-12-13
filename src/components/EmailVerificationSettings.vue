<script setup>
import { onMounted, ref } from 'vue'
import { emailVerificationStatus, requestEmailVerification } from '../services/accountRecovery.js'

const { accountId } = defineProps({ accountId: { type: String, required: true } })
const verified = ref(null)
const password = ref('')
const pending = ref(false)
const message = ref('')
const errorMessage = ref('')

onMounted(async () => {
  try {
    const result = await emailVerificationStatus(accountId)
    verified.value = result.verified
  } catch (error) {
    errorMessage.value = error.message
  }
})

async function submit() {
  if (pending.value) return
  pending.value = true
  message.value = ''
  errorMessage.value = ''
  try {
    const result = await requestEmailVerification(accountId, password.value)
    message.value = result.message
  } catch (error) {
    errorMessage.value = error.message
  } finally {
    password.value = ''
    pending.value = false
  }
}
</script>

<template>
  <section aria-labelledby="email-verification-heading">
    <h3 id="email-verification-heading" class="profile-password-heading">Email verification</h3>
    <p v-if="verified">Email verified.</p>
    <form v-else-if="verified === false" @submit.prevent="submit">
      <p class="form-hint">Verify this address to use it for password resets.</p>
      <label for="verify-current-password">Current password for email verification</label>
      <input id="verify-current-password" v-model="password" type="password" autocomplete="current-password" required :disabled="pending" />
      <button type="submit" :disabled="pending">{{ pending ? 'Requesting…' : 'Send verification link' }}</button>
    </form>
    <p v-if="message" role="status" class="profile-success">{{ message }}</p>
    <p v-if="errorMessage" role="alert" class="profile-error">{{ errorMessage }}</p>
  </section>
</template>
