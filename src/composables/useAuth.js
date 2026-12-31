import { computed, readonly } from 'vue'
import { authError, authTransitions, currentUser, isAuthLoading, sessionEnded } from './authState.js'
import {
  advanceAuthEpoch, ApiError, clearCsrfToken, refreshCsrfToken, request,
  setAccountIdSource, setSessionExpiredHandler,
} from '../services/apiClient.js'
import { resetLibrary, useLibrary } from './useLibrary.js'
import { resetLists } from './useLists.js'
import { checkLegacyImport, interruptLegacyImport, resetImportPrompt } from './useLegacyImport.js'
import { heldTierListDraft } from './tierListDraftState.js'

const { loadLibrary } = useLibrary()
let bootstrapPromise = null
let accountVersion = 0

function setAccount(user, ended = false) {
  accountVersion++
  advanceAuthEpoch()
  clearCsrfToken()
  resetLibrary()
  resetLists()
  resetImportPrompt()
  if (user && heldTierListDraft.value?.account !== user.id) heldTierListDraft.value = null
  // De synchrone accountwatcher moet weten of het concept bij sessieverlies bewaard moet blijven.
  sessionEnded.value = ended
  currentUser.value = user
}

setAccountIdSource(() => currentUser.value?.id)
setSessionExpiredHandler(() => {
  if (currentUser.value) {
    setAccount(null, true)
    authError.value = 'Your session ended. Please log in again.'
  }
})

function finishAuthentication(user) {
  setAccount(user)
  authError.value = ''
  isAuthLoading.value = false
  checkLegacyImport()
  void loadLibrary().catch(() => { /* De Library toont haar eigen foutstatus. */ })
}

export function useAuth() {
  async function refreshCurrentUser() {
    const version = accountVersion
    const accountId = currentUser.value?.id
    try {
      const data = await request('/api/v1/auth/me', { accountId, handleUnauthorized: false, timeoutMs: 11000 })
      if (version !== accountVersion) return
      if (!data?.user?.id || (accountId !== undefined && data.user.id !== accountId)) {
        throw new ApiError('Could not verify your account.', 0, 'invalid_response')
      }
      finishAuthentication(data.user)
    } catch (error) {
      if (version !== accountVersion) return
      setAccount(null, Boolean(accountId))
      if (error.status === 401) authError.value = ''
      else authError.value = error.message
    } finally {
      isAuthLoading.value = false
    }
  }

  function bootstrapAuth() {
    if (!bootstrapPromise) bootstrapPromise = refreshCurrentUser()
    return bootstrapPromise
  }

  async function authenticate(path, email, password) {
    const version = accountVersion
    authError.value = ''
    authTransitions.value++
    const interrupted = interruptLegacyImport()
    try {
      const data = await request(path, {
        method: 'POST', body: { email, password }, handleUnauthorized: false,
      })
      if (version !== accountVersion) return
      finishAuthentication(data.user)
      return data.user
    } catch (error) {
      if (version === accountVersion) {
        authError.value = error.message
        if (interrupted) checkLegacyImport()
      }
      throw error
    } finally {
      authTransitions.value--
    }
  }

  async function logout() {
    const version = accountVersion
    const accountId = currentUser.value?.id
    if (!accountId) return
    authTransitions.value++
    const interrupted = interruptLegacyImport()
    try {
      await request('/api/v1/auth/logout', { method: 'POST', accountId, handleUnauthorized: false })
    } catch (error) {
      if (error.status !== 401) {
        if (interrupted && version === accountVersion) checkLegacyImport()
        throw error
      }
    } finally {
      authTransitions.value--
    }
    if (version !== accountVersion) return
    if (heldTierListDraft.value?.account === accountId) heldTierListDraft.value = null
    setAccount(null)
    authError.value = ''
  }

  async function updateProfile(settings) {
    const accountId = currentUser.value?.id
    const version = accountVersion
    const data = await request('/api/v1/profile', { method: 'PATCH', body: settings, accountId, timeoutMs: 11000 })
    if (version !== accountVersion || currentUser.value?.id !== accountId) {
      throw new ApiError('Request context changed.', 0, 'stale_request')
    }
    if (!accountId || data?.user?.id !== accountId) {
      throw new ApiError('Could not verify the profile update.', 0, 'invalid_response')
    }
    currentUser.value = data.user
    return data
  }

  async function changePassword(currentPassword, newPassword) {
    const version = accountVersion
    await request('/api/v1/account/password', {
      method: 'POST', body: { currentPassword, newPassword },
    })
    if (accountVersion !== version) return
    if (interruptLegacyImport()) checkLegacyImport()
    clearCsrfToken()
    try { await refreshCsrfToken(11000) } catch {
      if (accountVersion === version) clearCsrfToken()
    }
  }

  return {
    currentUser: readonly(currentUser), isAuthenticated: computed(() => Boolean(currentUser.value)),
    isAuthLoading: readonly(isAuthLoading), authError: readonly(authError),
    sessionEnded: readonly(sessionEnded),
    bootstrapAuth, refreshCurrentUser,
    login: (email, password) => authenticate('/api/v1/auth/login', email, password),
    logout,
    updateProfile, changePassword,
    updateDisplayName: async displayName => (await updateProfile({ displayName })).user,
  }
}
