<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuth } from '../composables/useAuth.js'
import { useTheme } from '../composables/useTheme.js'

const router = useRouter()
const route = useRoute()
const { currentUser, isAuthLoading, logout } = useAuth()
const { theme, toggleTheme } = useTheme()
const tierListsEnabled = import.meta.env?.VITE_TIER_LISTS_ENABLED === 'true'
const listsActive = computed(() => route.path === '/lists' || route.path.startsWith('/lists/'))
const tierListsActive = computed(() => route.path === '/tier-lists' || route.path.startsWith('/tier-lists/'))
const logoutError = ref('')
const isLoggingOut = ref(false)
const desktopMenu = ref(null)
const mobileMenu = ref(null)

function closeMenus() {
  for (const menu of [desktopMenu.value, mobileMenu.value]) {
    if (menu) menu.open = false
  }
}

function dismissMenu(event) {
  event.currentTarget.open = false
  event.currentTarget.querySelector('summary')?.focus()
}

function closeOutside(event) {
  for (const menu of [desktopMenu.value, mobileMenu.value]) {
    if (menu?.open && !menu.contains(event.target)) menu.open = false
  }
}
onMounted(() => document.addEventListener('click', closeOutside))
onUnmounted(() => document.removeEventListener('click', closeOutside))

watch(() => route.fullPath, closeMenus)

watch(currentUser, () => { logoutError.value = ''; closeMenus() })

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
  <header class="site-header">
    <div class="header-inner">
      <RouterLink class="brand" to="/" aria-label="MyFunList home"><span class="brand-mark" aria-hidden="true"><i /><i /><i /></span>MyFunList<span class="brand-dot" aria-hidden="true">.</span></RouterLink>

      <button type="button" class="theme-toggle mobile-theme-toggle"
        :aria-label="`Switch to ${theme === 'light' ? 'dark' : 'light'} mode`"
        :aria-pressed="theme === 'dark'" @click="toggleTheme">
        Theme: {{ theme === 'light' ? 'Light' : 'Dark' }}
      </button>

      <nav class="site-nav" aria-label="Main navigation">
        <RouterLink to="/">Home</RouterLink>
        <RouterLink to="/discover">Discover</RouterLink>
        <RouterLink to="/community">Community</RouterLink>
        <RouterLink to="/library">Library</RouterLink>
        <RouterLink to="/lists" :class="{ 'nav-section-active': listsActive }">Lists</RouterLink>
        <RouterLink v-if="tierListsEnabled" to="/tier-lists" :class="{ 'nav-section-active': tierListsActive }"
          :aria-current="tierListsActive ? 'page' : undefined">Tier Lists</RouterLink>
        <RouterLink to="/profile">Profile</RouterLink>
        <button type="button" class="theme-toggle" :aria-label="`Switch to ${theme === 'light' ? 'dark' : 'light'} mode`"
          :aria-pressed="theme === 'dark'" @click="toggleTheme">
          Theme: {{ theme === 'light' ? 'Light' : 'Dark' }}
        </button>
        <template v-if="!isAuthLoading">
          <template v-if="currentUser">
            <details ref="desktopMenu" class="account-menu" @keydown.esc.stop="dismissMenu">
              <summary>Account <span aria-hidden="true">⌄</span></summary>
              <div class="account-menu-panel"><span class="account-email">{{ currentUser.displayName || currentUser.email }}</span>
              <RouterLink to="/profile">Account settings</RouterLink>
              <button type="button" class="text-button" :disabled="isLoggingOut" @click="handleLogout">
              {{ isLoggingOut ? 'Logging out…' : 'Logout' }}
              </button></div>
            </details>
          </template>
          <template v-else>
            <RouterLink to="/login">Login</RouterLink>
            <RouterLink to="/register">Register</RouterLink>
          </template>
        </template>
      </nav>
      <details ref="mobileMenu" class="account-menu mobile-account-menu" @keydown.esc.stop="dismissMenu">
        <summary aria-label="Account menu"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><circle cx="12" cy="8" r="4" /><path d="M4 22v-2a8 8 0 0 1 16 0v2" /></svg></summary>
        <div class="account-menu-panel">
          <p v-if="isAuthLoading" role="status">Loading account…</p>
          <template v-else-if="currentUser"><span class="account-email">{{ currentUser.displayName || currentUser.email }}</span><RouterLink to="/profile">Account settings</RouterLink><button type="button" class="text-button" :disabled="isLoggingOut" @click="handleLogout">{{ isLoggingOut ? 'Logging out…' : 'Logout' }}</button></template>
          <template v-else><RouterLink to="/login">Login</RouterLink><RouterLink to="/register">Create an account</RouterLink></template>
        </div>
      </details>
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
    <RouterLink to="/community">
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="9" cy="8" r="3" /><path d="M3 20v-2a6 6 0 0 1 12 0v2m1-15a3 3 0 0 1 0 6m2 3a5 5 0 0 1 3 4v2" /></svg>
      <span>Community</span>
    </RouterLink>
    <RouterLink to="/library">
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3 4h5v17H3zM9.5 4h5v17h-5zM17 6l4 1-2 14-4-1z" /></svg>
      <span>Library</span>
    </RouterLink>
    <RouterLink to="/lists" :class="{ 'mobile-nav-active': listsActive }"
      :aria-current="listsActive ? 'page' : undefined">
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M8 6h13M8 12h13M8 18h13" /><path d="M3 6h1M3 12h1M3 18h1" /></svg>
      <span>Lists</span>
    </RouterLink>
    <RouterLink v-if="tierListsEnabled" to="/tier-lists" :class="{ 'mobile-nav-active': tierListsActive }"
      :aria-current="tierListsActive ? 'page' : undefined">
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3 5h18v4H3zM3 10h13v4H3zM3 15h9v4H3z" /></svg>
      <span>Tier Lists</span>
    </RouterLink>
    <RouterLink v-else :to="currentUser ? '/profile' : '/login'">
      <svg v-if="currentUser" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="8" r="4" /><path d="M4 21a8 8 0 0 1 16 0" /></svg>
      <svg v-else viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 3h8v18h-8M3 12h13m-5-5 5 5-5 5" /></svg>
      <span>{{ currentUser ? 'Profile' : 'Login' }}</span>
    </RouterLink>
  </nav>
</template>
