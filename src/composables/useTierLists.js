import { computed, onScopeDispose, ref, shallowRef, watch } from 'vue'
import { addMedia, cloneBoard, editCustomMedia, isDirty, lanes } from '../../prototypes/tier-lists/board.js'
import { getMediaKey } from '../domain/mediaIdentity.js'
import { customMediaCard, tierMediaKey } from '../domain/tierListCustomMedia.js'
import { boardContent, boardSave, boardSettings, isBoardId, libraryCard, MAX_BOARD_ITEMS, saveOutcome } from '../domain/tierLists.js'
import { rateLimitMessage } from '../services/apiClient.js'
import { tierListApi } from '../services/tierListRepository.js'
import { currentUser, sessionEnded } from './authState.js'
import { heldTierListDraft } from './tierListDraftState.js'
import { useLibrary } from './useLibrary.js'

const creationAttempt = shallowRef(null)
watch(() => currentUser.value?.id, () => { creationAttempt.value = null }, { flush: 'sync' })

const uncertain = error => ['network_error', 'request_timeout', 'invalid_response'].includes(error.code) || error.status >= 500
const missing = error => error.status === 404
const conflict = error => error.status === 409 && error.code === 'revision_conflict'
const cooldown = error => error.retryAfter || (error.status === 429 ? 60 : 0)

export function tierListError(error, fallback) {
  if (error.code === 'unknown_media') return 'Some items are unavailable in the catalogue. Remove or prepare them again before saving.'
  if (error.code === 'invalid_csrf') return error.message
  if (error.code === 'request_timeout') return 'The request timed out. Please try again.'
  if (error.code === 'network_error') return 'We could not reach MyFunList. Check your connection and try again.'
  if (error.status === 429) return rateLimitMessage(error)
  if (error.code === 'resource_limit') return error.message
  if (error.code === 'edition_unavailable') return 'This Edition could not be verified. Search again, then inspect and select the returned Edition.'
  if (error.status === 403) return 'You do not have access to this request.'
  if (error.code === 'media_not_found') return 'The provider could not find this exact item.'
  return fallback
}

export function useTierLists(context, { api = tierListApi, attempt = creationAttempt,
  held = heldTierListDraft, ended = sessionEnded,
  makeKey = () => globalThis.crypto.randomUUID(), now = Date.now } = {}) {
  const boards = shallowRef([])
  const { displayLibraryItems, isLibraryLoaded } = useLibrary()
  const savedIgdbEntries = computed(() => {
    if (!isLibraryLoaded.value || currentUser.value?.igdbPilot !== true || currentUser.value.id !== context().account) return new Map()
    return new Map(displayLibraryItems.value.filter(({ media }) => media.source === 'igdb')
      .map(({ media }) => [getMediaKey(media), media]))
  })
  const cursor = ref(null)
  const loading = ref(false)
  const loadError = ref('')
  const unavailable = ref(false)
  const saved = shallowRef(null)
  const draft = ref(null)
  const dirty = computed(() => !!draft.value && !!saved.value && isDirty(draft.value, saved.value))
  const hasHeldDraft = computed(() => Boolean(held.value))
  const recoveryBoardId = computed(() => held.value?.account === context().account ? held.value?.saved.id : undefined)
  const recoveryBlocksEditing = computed(() => Boolean(recoveryBoardId.value && recoveryBoardId.value !== context().id))
  const recovered = ref(false)
  const includedKeys = computed(() => new Set(draft.value ? lanes(draft.value).flatMap(tier => tier.items.map(tierMediaKey)) : []))
  const creating = ref(false)
  const createError = ref('')
  const pendingCreation = computed(() => attempt.value?.account === context().account ? attempt.value : null)
  const saving = ref(false)
  const saveError = ref('')
  const savedMessage = ref('')
  const pendingSave = shallowRef(null)
  const remote = shallowRef(null)
  const conflictFound = ref(false)
  const verifyNeeded = ref(false)
  const mutationCooldownUntil = ref(0)
  const deleting = ref(false)
  const preparing = ref(false)
  const prepareCooldownUntil = ref(0)
  let generation = 0
  let prepareOperation = null
  let activeAccount

  function operation() {
    const version = generation
    return () => version === generation
  }

  function adopt(board, message = '', fromRecovery = false) {
    recovered.value = fromRecovery
    saved.value = board
    draft.value = cloneBoard(board)
    pendingSave.value = null
    remote.value = null
    conflictFound.value = false
    verifyNeeded.value = false
    saveError.value = ''
    savedMessage.value = message
    unavailable.value = false
  }

  function restore(latest, snapshot) {
    const { saved: baseline, draft: local } = snapshot
    held.value = null
    if (latest.revision === baseline.revision) {
      const { title, description, allowedTypes, tiers, unranked } = local
      adopt(latest, '', true)
      draft.value = cloneBoard({ ...latest, title, description, allowedTypes, tiers, unranked })
      return
    }
    let outcome
    try {
      outcome = saveOutcome(latest, baseline, { ...boardContent(local), revision: baseline.revision })
    } catch { /* Ongeldige lokale invoer blijft beschikbaar voor vergelijking. */ }
    if (outcome === 'saved') {
      adopt(latest, 'Save confirmed', true)
      return
    }
    adopt(baseline, '', true)
    draft.value = cloneBoard(local)
    showConflict(latest)
  }

  function discardRecovery() {
    if (recoveryBoardId.value) held.value = null
  }

  async function load(more = false) {
    const { account, section, id } = context()
    if (!account || loading.value || (more && !cursor.value)) return
    const isCurrent = operation()
    loadError.value = ''
    loading.value = true
    try {
      if (section === 'tier-lists-board') {
        if (!isBoardId(id)) throw { status: 404 }
        const recovery = recoveryBoardId.value === id ? held.value : null
        const board = await api.get(id, isCurrent)
        if (!isCurrent()) return
        if (recovery && held.value === recovery) restore(board, recovery)
        else adopt(board)
      } else {
        const page = await api.list(more ? cursor.value : null, isCurrent)
        if (!isCurrent()) return
        boards.value = more ? [...boards.value, ...page.boards] : page.boards
        cursor.value = page.nextCursor
      }
    } catch (error) {
      if (!isCurrent()) return
      unavailable.value = section === 'tier-lists-board' && (missing(error) || (recoveryBoardId.value === id && error.status === 403))
      loadError.value = unavailable.value ? 'This tier list is unavailable or was deleted.'
        : tierListError(error, section === 'tier-lists-board' ? 'We couldn’t load this tier list.' : 'We couldn’t load your tier lists.')
    } finally {
      if (isCurrent()) loading.value = false
    }
  }

  watch([() => context().account, () => context().section, () => context().id], ([account, section]) => {
    if (!account && activeAccount && ended.value && dirty.value && !held.value) {
      held.value = { account: activeAccount, saved: saved.value, draft: JSON.parse(JSON.stringify(draft.value)) }
    }
    generation++
    boards.value = []
    cursor.value = null
    saved.value = null
    draft.value = null
    remote.value = null
    pendingSave.value = null
    loadError.value = ''
    createError.value = ''
    saveError.value = ''
    savedMessage.value = ''
    loading.value = false
    creating.value = false
    saving.value = false
    deleting.value = false
    unavailable.value = false
    conflictFound.value = false
    verifyNeeded.value = false
    recovered.value = false
    mutationCooldownUntil.value = 0
    if (activeAccount !== account) {
      activeAccount = account
      prepareOperation = null
      preparing.value = false
      prepareCooldownUntil.value = 0
    }
    if (account && ['tier-lists', 'tier-lists-board'].includes(section)) void load()
  }, { immediate: true, flush: 'sync' })
  onScopeDispose(() => { generation++ })

  async function create(fields) {
    const { account } = context()
    if (!account || recoveryBoardId.value || creating.value || now() < mutationCooldownUntil.value) return null
    const isCurrent = operation()
    createError.value = ''
    let pending = pendingCreation.value
    try {
      if (!pending) {
        pending = { account, body: boardSettings(fields), key: makeKey() }
        attempt.value = pending
      }
      creating.value = true
      const board = await api.create(pending.body, pending.key, isCurrent)
      if (!isCurrent()) return null
      attempt.value = null
      return board
    } catch (error) {
      if (!isCurrent()) return null
      if (!uncertain(error)) attempt.value = null
      mutationCooldownUntil.value = now() + cooldown(error) * 1000
      createError.value = uncertain(error) ? 'Creation could not be confirmed. Retry with the same settings to recover the board.'
        : tierListError(error, error.message && error.status === undefined ? error.message : 'We couldn’t create this tier list.')
      return null
    } finally {
      if (isCurrent()) creating.value = false
    }
  }

  async function reconcile(isCurrent) {
    const pending = pendingSave.value
    if (!pending || !saved.value || !isCurrent()) return
    try {
      const latest = await api.get(saved.value.id, isCurrent)
      if (!isCurrent()) return
      const outcome = pending.body ? saveOutcome(latest, saved.value, pending.body) : 'conflict'
      if (outcome === 'saved' && !pending.conflict) {
        adopt(latest, 'Save confirmed')
      } else if (outcome === 'unchanged' && !pending.conflict) {
        verifyNeeded.value = false
        saveError.value = 'The server still has your previous revision. You can retry Save or check again.'
      } else {
        showConflict(latest)
      }
    } catch (error) {
      if (!isCurrent()) return
      unavailable.value = missing(error)
      verifyNeeded.value = !unavailable.value
      saveError.value = unavailable.value ? 'This tier list is unavailable or was deleted. Your draft is still here.'
        : 'We couldn’t check the server version. Your draft is still here.'
    }
  }

  function showConflict(latest) {
    verifyNeeded.value = false
    conflictFound.value = true
    remote.value = latest
    saveError.value = 'This tier list changed on the server. Your draft is still here. Compare the latest version before reloading.'
  }

  async function verifySave() {
    if (!pendingSave.value || saving.value || unavailable.value) return
    const isCurrent = operation()
    saving.value = true
    try { await reconcile(isCurrent) } finally { if (isCurrent()) saving.value = false }
  }

  async function save() {
    if (recoveryBlocksEditing.value || !dirty.value || saving.value || deleting.value || conflictFound.value || unavailable.value
      || verifyNeeded.value || now() < mutationCooldownUntil.value) return
    const isCurrent = operation()
    const baseline = saved.value
    let body
    saveError.value = ''
    savedMessage.value = ''
    try { body = boardSave(draft.value, baseline, savedIgdbEntries.value) } catch (error) { saveError.value = error.message; return }
    saving.value = true
    pendingSave.value = null
    try {
      const result = await api.save(baseline.id, body, isCurrent)
      if (!isCurrent()) return
      if (saveOutcome(result, baseline, body) !== 'saved') {
        pendingSave.value = { body, conflict: false }
        await reconcile(isCurrent)
      } else adopt(result, 'All changes saved')
    } catch (error) {
      if (!isCurrent()) return
      if (conflict(error) || uncertain(error)) {
        conflictFound.value = conflict(error)
        pendingSave.value = { body, conflict: conflictFound.value }
        await reconcile(isCurrent)
      } else {
        unavailable.value = missing(error)
        mutationCooldownUntil.value = now() + cooldown(error) * 1000
        saveError.value = unavailable.value ? 'This tier list is unavailable or was deleted. Your draft is still here.'
          : error.code === 'invalid_csrf' ? 'Your session changed. Your draft is still here. Try saving again.'
            : tierListError(error, 'We couldn’t save this tier list. Your draft is still here.')
      }
    } finally {
      if (isCurrent()) saving.value = false
    }
  }

  function reloadLatest() {
    if (remote.value) adopt(remote.value, 'Latest version loaded')
  }

  async function deleteBoard() {
    if (recoveryBlocksEditing.value || !saved.value || saving.value || deleting.value || dirty.value || verifyNeeded.value || conflictFound.value
      || unavailable.value || now() < mutationCooldownUntil.value) return false
    const id = saved.value.id
    const isCurrent = operation()
    deleting.value = true
    saveError.value = ''
    try {
      await api.remove(id, saved.value.revision, isCurrent)
      return isCurrent()
    } catch (error) {
      if (!isCurrent()) return false
      if (missing(error)) return true
      if (conflict(error) || uncertain(error)) {
        pendingSave.value = { conflict: true }
        await reconcile(isCurrent)
        if (isCurrent() && unavailable.value) return true
      } else {
        const retryAfter = cooldown(error)
        mutationCooldownUntil.value = retryAfter ? now() + retryAfter * 1000 : 0
        saveError.value = tierListError(error, 'We couldn’t delete the tier list.')
      }
      return false
    } finally {
      if (isCurrent()) deleting.value = false
    }
  }

  function draftEditable() {
    return draft.value && !recoveryBlocksEditing.value && !unavailable.value && !saving.value && !deleting.value && !verifyNeeded.value
      && (!pendingSave.value || conflictFound.value)
  }

  function insertInDraft(media) {
    if (!draftEditable() || includedKeys.value.size >= MAX_BOARD_ITEMS) return false
    const added = addMedia(draft.value, media)
    if (added) savedMessage.value = ''
    return added
  }

  function addToDraft(media) {
    if (media?.source !== 'igdb') return insertInDraft(media)
    const exact = libraryCard(savedIgdbEntries.value.get(getMediaKey(media)))
    return !!exact && insertInDraft(exact)
  }

  function addCustom(fields) {
    if (!globalThis.crypto?.randomUUID) return false
    const card = customMediaCard({ ...fields, sourceId: globalThis.crypto.randomUUID() })
    return !!card && insertInDraft(card)
  }

  function editCustom(media) {
    if (!draftEditable()) return false
    const card = customMediaCard(media)
    const edited = !!card && editCustomMedia(draft.value, card)
    if (edited) savedMessage.value = ''
    return edited
  }

  async function prepare(media, pickerIsCurrent = () => true) {
    if (media?.source === 'igdb' || !draft.value || !saved.value || preparationBlocked() || includedKeys.value.has(getMediaKey(media))
      || !draft.value.allowedTypes.includes(media?.mediaType) || includedKeys.value.size >= MAX_BOARD_ITEMS) return false
    const boardIsCurrent = operation()
    const isCurrent = () => boardIsCurrent() && pickerIsCurrent()
    const account = context().account
    const token = {}
    prepareOperation = token
    preparing.value = true
    try {
      const card = await api.prepare(saved.value.id, media, isCurrent)
      return isCurrent() && card?.source !== 'igdb' && insertInDraft(card)
    } catch (error) {
      if (prepareOperation === token && context().account === account && (error.status === 429 || error.retryAfter)) {
        prepareCooldownUntil.value = now() + cooldown(error) * 1000
      }
      if (boardIsCurrent() && error.code === 'tier_list_not_found') {
        unavailable.value = true
        saveError.value = 'This tier list is unavailable or was deleted. Your draft is still here.'
      }
      if (isCurrent()) throw error
      return false
    } finally {
      if (prepareOperation === token) {
        prepareOperation = null
        preparing.value = false
      }
    }
  }

  function preparationBlocked() {
    const { account } = context()
    return !account || recoveryBlocksEditing.value || unavailable.value || saving.value || deleting.value || preparing.value || verifyNeeded.value
      || (pendingSave.value && !conflictFound.value) || now() < prepareCooldownUntil.value
  }

  return { boards, cursor, loading, loadError, unavailable, saved, draft, dirty, includedKeys, load,
    hasHeldDraft, recoveryBoardId, recoveryBlocksEditing, discardRecovery, recovered,
    creating, createError, pendingCreation, create, saving, saveError, savedMessage, pendingSave,
    remote, conflictFound, verifyNeeded, mutationCooldownUntil, save, verifySave, reloadLatest,
    deleting, deleteBoard, addToDraft, addCustom, editCustom, preparing, prepare, prepareCooldownUntil }
}
