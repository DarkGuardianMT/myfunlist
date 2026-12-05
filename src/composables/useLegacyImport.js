import { computed, readonly, ref } from 'vue'
import { authTransitions, currentUser } from './authState.js'
import { useLibrary } from './useLibrary.js'
import { getAuthEpoch, rateLimitMessage } from '../services/apiClient.js'
import {
  importLegacyItems, isImportCompleted, legacyCandidate, markImportCompleted,
  importFingerprint,
} from '../services/legacyImport.js'

const offerVisible = ref(false)
const isImporting = ref(false)
const importSummary = ref(null)
const importError = ref('')
let candidate = []
const dismissed = new Set()
const interrupted = new Set()
let activeImport = null
let resume = null
const importWait = ref(null)

export function interruptLegacyImport() {
  if (!activeImport) return false
  interrupted.add(activeImport.key)
  activeImport.controller.abort()
  activeImport = null
  isImporting.value = false
  importWait.value = null
  return true
}

export function resetImportPrompt() {
  interruptLegacyImport()
  offerVisible.value = false
  isImporting.value = false
  importSummary.value = null
  importError.value = ''
  candidate = []
  resume = null
  importWait.value = null
}

export function checkLegacyImport() {
  resetImportPrompt()
  if (!currentUser.value) return
  candidate = legacyCandidate()
  const key = `${currentUser.value.id}:${importFingerprint(candidate)}`
  offerVisible.value = candidate.length > 0
    && !isImportCompleted(currentUser.value.id, candidate)
    && !dismissed.has(key)
  if (offerVisible.value && interrupted.has(key)) {
    importError.value = 'Your previous import was interrupted. Completed batches are kept and your browser copy is safe. You can retry.'
  }
}

export function useLegacyImport() {
  const { loadLibrary } = useLibrary()

  function dismissImport() {
    if (currentUser.value) dismissed.add(`${currentUser.value.id}:${importFingerprint(candidate)}`)
    offerVisible.value = false
    importSummary.value = null
    importError.value = ''
  }

  async function startImport() {
    if (!currentUser.value || !candidate.length || isImporting.value || authTransitions.value) return
    const userId = currentUser.value.id
    const epoch = getAuthEpoch()
    const items = candidate
    const operation = { controller: new AbortController(), key: `${userId}:${importFingerprint(items)}` }
    activeImport = operation
    const isCurrent = () => activeImport === operation && currentUser.value?.id === userId && getAuthEpoch() === epoch
    isImporting.value = true
    importSummary.value = null
    importError.value = ''
    let result
    try {
      result = await importLegacyItems(items, {
        accountId: userId, isCurrent, signal: operation.controller.signal,
        progress: resume?.key === operation.key ? resume.progress : null,
        onProgress({ summary, waitUntil, reason }) {
          if (!isCurrent()) return
          importSummary.value = summary
          importWait.value = waitUntil ? {
            time: new Date(waitUntil).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' }),
            shared: reason === 'provider_capacity',
          } : null
        },
      })
    } catch {
      if (isCurrent()) {
        importError.value = 'Import could not start. Your browser copy is safe.'
        isImporting.value = false
        activeImport = null
      }
      return
    }
    if (!isCurrent()) return
    importSummary.value = result.summary
    importWait.value = null
    resume = result.progress ? { key: operation.key, progress: result.progress } : null
    if (result.error) {
      const { code } = result.error
      if (code === 'resource_limit') {
        importError.value = 'Your Library is full. Remove an entry to make room, then resume. Your browser copy is safe.'
      } else if (['rate_limited', 'provider_capacity'].includes(code)) {
        importError.value = rateLimitMessage(result.error, 'import requests') + ' Your browser copy is safe.'
      } else {
        importError.value = 'Import paused. Completed items and your browser copy are safe. Resume when ready.'
      }
    } else if (result.summary.failed) importError.value = 'Some items could not be imported. Your browser copy is safe.'
    else {
      try { markImportCompleted(userId, items) } catch { /* Opslag kan uitgeschakeld zijn. */ }
      interrupted.delete(operation.key)
      offerVisible.value = false
    }
    // Vanaf hier bestaat de resterende actie alleen uit het vernieuwen van de Library.
    activeImport = null
    try { await loadLibrary(true) } catch {
      if (currentUser.value?.id === userId && getAuthEpoch() === epoch) {
        importError.value += ' Your account Library could not be refreshed.'
      }
    }
    if (currentUser.value?.id === userId && getAuthEpoch() === epoch) isImporting.value = false
  }

  return {
    offerVisible: readonly(offerVisible), isImporting: readonly(isImporting),
    canStartImport: computed(() => !isImporting.value && authTransitions.value === 0),
    importSummary: readonly(importSummary), importError: readonly(importError), importWait: readonly(importWait),
    dismissImport, startImport, pauseImport: () => activeImport?.controller.abort(),
  }
}
