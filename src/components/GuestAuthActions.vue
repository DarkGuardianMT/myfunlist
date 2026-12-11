<script setup>
import { authLocation } from '../router/authReturn.js'

defineProps({
  returnTo: String,
  loginLabel: { type: String, default: 'Login' },
})
</script>

<template>
  <div class="guest-auth-actions">
    <RouterLink class="guest-auth-actions__primary" :to="authLocation('/login', returnTo)">{{ loginLabel }}</RouterLink>
    <RouterLink :to="authLocation('/register', returnTo)">Register</RouterLink>
  </div>
</template>

<style scoped>
.guest-auth-actions { display: flex; flex-wrap: wrap; gap: 0.65rem; }
.guest-auth-actions a {
  display: inline-flex; align-items: center; justify-content: center;
  min-width: 44px; min-height: 44px; max-width: 100%; padding: 0.5rem 1rem;
  border: 1px solid var(--color-control-border); border-radius: var(--radius-control);
  background: var(--color-surface); color: var(--color-text); font-weight: 650; text-decoration: none;
}
.guest-auth-actions a:hover { background: var(--color-primary-soft); }
.guest-auth-actions .guest-auth-actions__primary {
  border-color: var(--color-primary); background: var(--color-primary); color: var(--color-on-primary);
}
.guest-auth-actions .guest-auth-actions__primary:hover {
  background: var(--color-primary-hover); color: var(--color-on-primary-hover);
}
</style>
