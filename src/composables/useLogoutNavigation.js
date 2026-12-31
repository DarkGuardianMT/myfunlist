import { ref, watch } from 'vue'
import { isNavigationFailure, NavigationFailureType, useRouter } from 'vue-router'
import { getAuthEpoch } from '../services/apiClient.js'
import { currentUser } from './authState.js'
import { useAuth } from './useAuth.js'

const confirmingLogout = ref(false)
const isLoggingOut = ref(false)
const logoutError = ref('')
let navigation = null
watch(() => currentUser.value?.id, () => { logoutError.value = '' })

export function pendingLogoutNavigation(to, from) {
  return to.fullPath === '/' && navigation?.from === from ? navigation : null
}

export function useLogoutNavigation() {
  const router = useRouter()
  const { logout } = useAuth()

  async function handleLogout() {
    if (confirmingLogout.value || isLoggingOut.value || !currentUser.value) return
    const epoch = getAuthEpoch()
    const attempt = { from: router.currentRoute.value, approved: false, blocked: false }
    navigation = attempt
    confirmingLogout.value = true
    logoutError.value = ''
    try {
      let failure = await router.push('/')
      // Een geweigerde terugactie kan de oorspronkelijke navigatie al hebben verdrongen.
      if (attempt.approved && isNavigationFailure(failure, NavigationFailureType.cancelled)
        && router.currentRoute.value === attempt.from && getAuthEpoch() === epoch) {
        failure = await router.push('/')
      }
      if (attempt.blocked && getAuthEpoch() === epoch) {
        logoutError.value = 'Wait for the current Tier List operation to finish, then log out again.'
      }
      if (failure && !isNavigationFailure(failure, NavigationFailureType.duplicated)) return
      if (router.currentRoute.value.fullPath !== '/' || getAuthEpoch() !== epoch) return
      isLoggingOut.value = true
      await logout()
    } catch (error) {
      if (getAuthEpoch() === epoch) logoutError.value = error.message
    } finally {
      navigation = null
      confirmingLogout.value = false
      isLoggingOut.value = false
    }
  }

  return { confirmingLogout, isLoggingOut, logoutError, handleLogout }
}
