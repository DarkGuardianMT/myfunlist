import { ApiError, request } from './apiClient.js'
import { readLegacyLibrary } from './legacyLibrary.js'

const COMPLETED_PREFIX = 'myfunlist_import_completed_'
const MAX_ITEMS = 50
const MAX_BYTES = 120 * 1024
const encoder = new TextEncoder()

function storage() {
  try { return typeof window === 'undefined' ? null : window.localStorage } catch { return null }
}

export function legacyCandidate() {
  return readLegacyLibrary()
}

export function importFingerprint(items) {
  const value = JSON.stringify(items.map(({ media, userMedia }) => [
    media.source, media.mediaType, media.sourceId,
    userMedia.status, userMedia.rating, userMedia.addedAt,
  ]))
  let hash = 2166136261
  for (let index = 0; index < value.length; index++) {
    hash ^= value.charCodeAt(index)
    hash = Math.imul(hash, 16777619)
  }
  return `${items.length}-${(hash >>> 0).toString(16)}`
}

export function isImportCompleted(userId, items) {
  return storage()?.getItem(`${COMPLETED_PREFIX}${userId}`) === importFingerprint(items)
}

export function markImportCompleted(userId, items) {
  storage()?.setItem(`${COMPLETED_PREFIX}${userId}`, importFingerprint(items))
}

export function toImportItem(item, importTimestamp) {
  const { media, userMedia } = item
  return {
    media: { source: media.source, mediaType: media.mediaType, sourceId: media.sourceId },
    userMedia: {
      status: userMedia.status,
      rating: userMedia.rating,
      // Een ontbrekende oude datum werd ooit als Unix epoch opgeslagen.
      addedAt: userMedia.addedAt === '1970-01-01T00:00:00.000Z'
        ? importTimestamp : userMedia.addedAt,
    },
  }
}

export function importChunks(items) {
  const chunks = []
  let chunk = []
  for (const item of items) {
    const candidate = [...chunk, item]
    if (candidate.length > MAX_ITEMS || encoder.encode(JSON.stringify({ items: candidate })).length > MAX_BYTES) {
      if (!chunk.length) throw new Error('A saved item is too large to import.')
      chunks.push(chunk)
      chunk = [item]
      if (encoder.encode(JSON.stringify({ items: chunk })).length > MAX_BYTES) {
        throw new Error('A saved item is too large to import.')
      }
    } else {
      chunk = candidate
    }
  }
  if (chunk.length) chunks.push(chunk)
  return chunks
}

function waitForRetry(delay, signal) {
  return new Promise(resolve => {
    const done = () => {
      clearTimeout(timer)
      signal?.removeEventListener('abort', done)
      resolve()
    }
    const timer = setTimeout(done, delay)
    signal?.addEventListener('abort', done, { once: true })
    if (signal?.aborted) done()
  })
}

export async function importLegacyItems(items, {
  accountId, isCurrent = () => true, signal, progress, onProgress = () => {},
} = {}) {
  const timestamp = new Date().toISOString()
  const chunks = progress ? [...progress.chunks] : importChunks(items.map((item) => toImportItem(item, timestamp)))
  if (chunks.some(chunk => chunk.some(item => item.media.source.trim() === 'igdb'))) {
    throw new Error('IGDB games cannot be imported.')
  }
  const summary = progress ? { ...progress.summary }
    : { total: items.length, imported: 0, existing: 0, duplicate: 0, failed: 0, pending: items.length }
  const interrupted = () => new ApiError('Import interrupted.', 0, 'stale_request')
  const invalid = () => new ApiError('The import returned an invalid response.', 0, 'invalid_response')

  const deadline = Date.now() + 2 * 60 * 60 * 1000
  let requests = 0
  let waitsWithoutProgress = 0
  let waitUntil = progress?.waitUntil || 0
  let waitReason = progress?.waitReason
  const pause = error => ({ summary, error, progress: { chunks, summary, waitUntil, waitReason } })
  const schedule = error => {
    const seconds = error.retryAfter
    if (!Number.isInteger(seconds) || seconds < 1 || seconds > 3600
      || !['rate_limited', 'provider_capacity', 'provider_busy', 'provider_unavailable', 'service_unavailable'].includes(error.code)) return false
    waitUntil = Date.now() + seconds * 1000 + Math.floor(Math.random() * 500)
    waitReason = error.code
    return ++waitsWithoutProgress <= 6 && waitUntil < deadline
  }

  while (chunks.length > 0) {
    const chunk = chunks[0]
    try {
      if (!isCurrent() || signal?.aborted) throw interrupted()
      if (requests >= 360 || Date.now() >= deadline) {
        return pause(new ApiError('Import paused.', 0, 'import_deferred'))
      }
      if (waitUntil > Date.now()) {
        onProgress({ summary: { ...summary }, waitUntil, reason: waitReason })
        await waitForRetry(waitUntil - Date.now(), signal)
        if (!isCurrent() || signal?.aborted) throw interrupted()
        if (Date.now() >= deadline) return pause(new ApiError('Import paused.', 0, 'import_deferred'))
      }
      waitUntil = 0
      onProgress({ summary: { ...summary }, waitUntil })
      requests++
      const result = await request('/api/v1/library/import', {
        method: 'POST', body: { items: chunk }, isCurrent, signal, timeoutMs: 12000,
        headers: accountId === undefined ? undefined : { 'X-Account-Id': accountId },
      })
      if (!isCurrent() || signal?.aborted) throw interrupted()
      const statuses = ['imported', 'existing', 'duplicate', 'failed']
      const counts = statuses.map((status) => result.summary?.[status])
      const indices = result.continuation ? result.continuation.indices : []
      if (counts.some((count) => !Number.isInteger(count) || count < 0)
        || counts.reduce((total, count) => total + count, 0) !== chunk.length
        || !Array.isArray(indices) || new Set(indices).size !== indices.length || indices.length > counts[3]
        || indices.some((index) => !Number.isInteger(index) || index < 0 || index >= chunk.length
          || result.results?.[index]?.status !== 'failed')) throw invalid()

      for (const [index, status] of statuses.entries()) summary[status] += counts[index]
      summary.failed -= indices.length
      const completed = chunk.length - indices.length
      summary.pending -= completed
      if (completed) waitsWithoutProgress = 0
      onProgress({ summary: { ...summary }, waitUntil: 0 })

      if (indices.length === 0) {
        chunks.shift()
        continue
      }

      chunks[0] = indices.map((index) => chunk[index])
      const { reason, retryAfter } = result.continuation
      // Ga alleen verder bij aantoonbare voortgang en zonder serverpauze.
      if (reason || indices.length === chunk.length) {
        const error = new ApiError('Import paused.', 0, reason || 'import_deferred')
        if (Number.isInteger(retryAfter) && retryAfter > 0) error.retryAfter = retryAfter
        if (!schedule(error)) return pause(error)
      }
    } catch (error) {
      if (!isCurrent() || signal?.aborted) return pause(interrupted())
      if (!schedule(error)) return pause(error)
    }
  }
  return { summary, error: null }
}
