import { ApiError, rateLimitMessage, request } from './apiClient.js'
import { isIgdbCover, isIgdbId } from '../domain/igdb.js'

const SEARCH_TIMEOUT_MS = 11000

async function searchMedia(mediaType, query, { requestImpl = request, signal, accountId } = {}) {
  const normalizedQuery = typeof query === 'string' ? query.trim() : ''
  if (!normalizedQuery) return []

  const igdb = mediaType === 'game' && accountId !== undefined
  const results = await requestImpl(`/api/v1/discover/${mediaType}?q=${encodeURIComponent(normalizedQuery)}${igdb ? '&provider=igdb' : ''}`, {
    handleUnauthorized: false,
    timeoutMs: SEARCH_TIMEOUT_MS,
    ...(signal && { signal }),
    ...(igdb && { cache: 'no-store', headers: { 'X-Account-Id': accountId } }),
  })
  const source = mediaType === 'game' ? (igdb ? 'igdb' : 'rawg') : 'tmdb'
  if (!Array.isArray(results) || results.some((item) =>
    !item || item.source !== source || item.mediaType !== mediaType ||
    typeof item.sourceId !== 'string' || !item.sourceId ||
    typeof item.title !== 'string' || !item.title ||
    (mediaType === 'game' && !Array.isArray(item.platforms)) ||
    igdb && (!isIgdbId(item.sourceId) || item.coverImage != null && !isIgdbCover(item.coverImage)))) {
    throw new ApiError('The server returned an invalid response.', 0, 'invalid_response')
  }
  return results
}

export function searchMovies(query, options = {}) {
  return searchMedia('movie', query, options)
}

export function searchTvShows(query, options = {}) {
  return searchMedia('tv', query, options)
}

export function searchGames(query, options = {}) {
  const { requestImpl, signal } = options
  return searchMedia('game', query, { requestImpl, signal })
}

export function searchIgdbGames(query, { accountId, requestImpl, signal } = {}) {
  if (typeof accountId !== 'string' || !accountId) {
    return Promise.reject(new ApiError('IGDB is unavailable for this session.', 404, 'not_found'))
  }
  return searchMedia('game', query, { requestImpl, signal, accountId })
}

function errorMessage(error, provider, noun) {
  if (error instanceof ApiError) {
    if (['rate_limited', 'provider_capacity'].includes(error.code)) {
      return error.retryAfter ? rateLimitMessage(error) : error.message
    }
    if (error.code === 'provider_unavailable') {
      return `${provider} is temporarily unavailable. Please try again in a moment.`
    }
    if (error.code === 'provider_error' || error.code === 'invalid_response') {
      return `${provider} returned an unexpected response. Please try again later.`
    }
    if (error.code === 'request_timeout') {
      return 'The search timed out. Please try again.'
    }
    if (error.code === 'network_error') {
      return 'We could not reach MyFunList. Check your connection and try again.'
    }
  }
  return `We could not load ${noun} right now. Please try again in a moment.`
}

export function getTmdbErrorMessage(error) {
  return errorMessage(error, 'TMDB', 'results from TMDB')
}

export function getRawgErrorMessage(error) {
  return errorMessage(error, 'RAWG', 'games from RAWG')
}

export function getIgdbErrorMessage(error) {
  if (error.status === 401 || error.status === 404) return 'IGDB is unavailable for this session.'
  return errorMessage(error, 'IGDB', 'games from IGDB')
}
