<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuth } from '../composables/useAuth.js'
import { useTheme } from '../composables/useTheme.js'

const router = useRouter()
const route = useRoute()
const { currentUser, isAuthLoading, logout } = useAuth()
const { theme, toggleTheme } = useTheme()
const listsCurrent = computed(() => {
  if (route.name === 'lists') return 'page'
  if (route.meta.listsSection) return 'location'
})
const logoutError = ref('')
const isLoggingOut = ref(false)
const accountMenu = ref(null)

function closeMenu() {
  if (accountMenu.value) accountMenu.value.open = false
}

function dismissMenu(event) {
  closeMenu()
  event.currentTarget.querySelector('summary')?.focus()
}

function closeOutside(event) {
  if (!accountMenu.value?.contains(event.target)) closeMenu()
}
onMounted(() => document.addEventListener('click', closeOutside))
onUnmounted(() => document.removeEventListener('click', closeOutside))

watch(() => route.fullPath, closeMenu)

watch(currentUser, () => { logoutError.value = ''; closeMenu() })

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
</script>

<template>
  <header class="site-header app-header">
    <div class="header-inner">
      <RouterLink class="brand" to="/" aria-label="MyFunList home"><span class="brand-mark" aria-hidden="true"><i /><i /><i /></span>MyFunList<span class="brand-dot" aria-hidden="true">.</span></RouterLink>

      <nav class="site-nav" aria-label="Main navigation">
        <RouterLink to="/discover">Discover</RouterLink>
        <RouterLink to="/library">Library</RouterLink>
        <RouterLink to="/lists" :aria-current="listsCurrent">Lists</RouterLink>
        <RouterLink to="/community">Community</RouterLink>
      </nav>

      <div class="header-actions">
        <button type="button" class="theme-toggle"
          :aria-label="theme === 'light' ? 'Switch to dark mode' : 'Switch to light mode'" @click="toggleTheme">
          <svg v-if="theme === 'dark'" viewBox="0 0 24 24" aria-hidden="true">
            <circle cx="12" cy="12" r="4" /><path d="M12 2v2m0 16v2M2 12h2m16 0h2M4.9 4.9l1.4 1.4m11.4 11.4 1.4 1.4m0-14.2-1.4 1.4M6.3 17.7l-1.4 1.4" />
          </svg>
          <svg v-else viewBox="0 0 24 24" aria-hidden="true">
            <path d="M20.9 13.3A9 9 0 0 1 10.7 3.1a9 9 0 1 0 10.2 10.2Z" />
          </svg>
        </button>
        <div v-if="!isAuthLoading && !currentUser" class="guest-actions">
          <RouterLink to="/login">Login</RouterLink>
          <RouterLink to="/register">Register</RouterLink>
        </div>
        <details ref="accountMenu" class="account-menu" :class="{ 'guest-account-menu': !currentUser }"
          @keydown.esc.stop="dismissMenu">
          <summary aria-label="Account menu">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4" /><path d="M4 22v-2a8 8 0 0 1 16 0v2" /></svg>
            <span>Account</span>
          </summary>
          <div class="account-menu-panel">
            <p v-if="isAuthLoading" role="status">Loading account…</p>
            <template v-else-if="currentUser">
              <span class="account-email">{{ currentUser.displayName || currentUser.email }}</span>
              <RouterLink to="/profile">Account settings</RouterLink>
              <button type="button" class="text-button" :disabled="isLoggingOut" @click="handleLogout">
                {{ isLoggingOut ? 'Logging out…' : 'Logout' }}
              </button>
            </template>
            <template v-else>
              <RouterLink to="/login">Login</RouterLink>
              <RouterLink to="/register">Create an account</RouterLink>
            </template>
          </div>
        </details>
      </div>
    </div>
    <p v-if="logoutError" class="header-error" role="alert">{{ logoutError }}</p>
  </header>

  <nav class="mobile-nav" aria-label="Mobile navigation">
    <RouterLink to="/">
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7H9v7H4a1 1 0 0 1-1-1z" /></svg>
      <span>Home</span>
    </RouterLink>
    <RouterLink to="/discover">
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="10.8" cy="10.8" r="6.8" /><path d="m16 16 5 5" /></svg>
      <span>Discover</span>
    </RouterLink>
    <RouterLink to="/library">
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3 4h5v17H3zM9.5 4h5v17h-5zM17 6l4 1-2 14-4-1z" /></svg>
      <span>Library</span>
    </RouterLink>
    <RouterLink to="/lists" :aria-current="listsCurrent">
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M8 6h13M8 12h13M8 18h13" /><path d="M3 6h1M3 12h1M3 18h1" /></svg>
      <span>Lists</span>
    </RouterLink>
    <RouterLink to="/community">
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="9" cy="8" r="3" /><path d="M3 20v-2a6 6 0 0 1 12 0v2m1-15a3 3 0 0 1 0 6m2 3a5 5 0 0 1 3 4v2" /></svg>
      <span>Community</span>
    </RouterLink>
  </nav>
</template>
