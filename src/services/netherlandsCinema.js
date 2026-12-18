import { request } from './apiClient.js'
import { isSupportedMediaIdentity } from '../domain/mediaIdentity.js'

const DAY_MS = 86400000
let cached
let pending

function parseCollection(data) {
  if (data?.source !== 'tmdb' || data.region !== 'NL' || typeof data.stale !== 'boolean'
    || !Number.isFinite(Date.parse(data.checkedAt)) || !Array.isArray(data.items) || data.items.length > 10) return null
  const seen = new Set()
  let rank = 0
  for (const movie of data.items) {
    if (!isSupportedMediaIdentity(movie) || movie.mediaType !== 'movie' || typeof movie.title !== 'string'
      || !movie.title.trim() || !Number.isInteger(movie.rank) || movie.rank <= rank || movie.rank > 10
      || seen.has(movie.sourceId)) return null
    seen.add(movie.sourceId)
    rank = movie.rank
  }
  return data
}

export function loadNetherlandsCinema() {
  if (cached?.expiresAt > Date.now()) return Promise.resolve(cached.collection)
  if (pending) return pending
  pending = request('/api/v1/collections/nl-cinema', { handleUnauthorized: false, timeoutMs: 11000 })
    .then(parseCollection)
    .catch(() => null)
    .then((collection) => {
      const now = Date.now()
      const expiresAt = collection
        ? Math.min(now + 300000, Date.parse(collection.checkedAt) + (collection.stale ? 2 : 1) * DAY_MS)
        : now + 5000
      cached = { collection, expiresAt }
      return collection
    })
    .finally(() => { pending = null })
  return pending
}
