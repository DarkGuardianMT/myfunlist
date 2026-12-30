import { ref, watch } from 'vue'
import { isNavigationFailure, NavigationFailureType, useRouter } from 'vue-router'
import { getAuthEpoch } from '../services/apiClient.js'
import { currentUser } from './authState.js'
import { useAuth } from './useAuth.js'

const confirmingLogout = ref(false)
const isLoggingOut = ref(false)
const logoutError = ref('')
watch(() => currentUser.value?.id, () => { logoutError.value = '' })

export function useLogoutNavigation() {
  const router = useRouter()
  const { logout } = useAuth()

  async function handleLogout() {
    if (confirmingLogout.value || isLoggingOut.value || !currentUser.value) return
    const epoch = getAuthEpoch()
    confirmingLogout.value = true
    logoutError.value = ''
    try {
      const failure = await router.push('/')
      if (failure && !isNavigationFailure(failure, NavigationFailureType.duplicated)) return
      if (router.currentRoute.value.fullPath !== '/' || getAuthEpoch() !== epoch) return
      isLoggingOut.value = true
      await logout()
    } catch (error) {
      if (getAuthEpoch() === epoch) logoutError.value = error.message
    } finally {
      confirmingLogout.value = false
      isLoggingOut.value = false
    }
  }

  return { confirmingLogout, isLoggingOut, logoutError, handleLogout }
}
