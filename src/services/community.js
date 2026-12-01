import { ApiError, request } from './apiClient.js'
import { isShareToken } from './listSharing.js'
import { normalizeUsername } from './publicProfiles.js'

export const MAX_COMMUNITY_QUERY = 120
const maxPage = 10000
export const communityTabs = [
  { key: 'lists', label: 'Custom Lists' },
  { key: 'tier-lists', label: 'Tier Lists' },
  { key: 'people', label: 'People' },
]
export const communityMedia = [
  { value: '', label: 'All media' },
  { value: 'book', label: 'Books' },
  { value: 'movie', label: 'Movies' },
  { value: 'tv', label: 'TV Shows' },
  { value: 'game', label: 'Games' },
]
export const communitySorts = [
  { value: 'newest', label: 'Newest' },
  { value: 'updated', label: 'Recently updated' },
  { value: 'name', label: 'Name A–Z' },
  { value: 'relevance', label: 'Relevance' },
]

export function normalizeCommunitySearch(value) {
  return typeof value === 'string'
    ? Array.from(value.replace(/\p{Cc}/gu, ' ').trim()).slice(0, MAX_COMMUNITY_QUERY).join('')
    : ''
}

export function readCommunityQuery(query, tierEnabled) {
  const allowedTabs = tierEnabled ? communityTabs : communityTabs.filter(tab => tab.key !== 'tier-lists')
  const kind = allowedTabs.find(tab => tab.key === query.kind)?.key ?? 'lists'
  const q = normalizeCommunitySearch(query.q)
  const media = kind !== 'people' ? communityMedia.find(option => option.value === query.media)?.value ?? '' : ''
  const defaultSort = q ? 'relevance' : 'newest'
  const sort = communitySorts.some(option => option.value === query.sort && (q || option.value !== 'relevance'))
    ? query.sort : defaultSort
  const page = (tierEnabled || query.kind !== 'tier-lists')
    && typeof query.page === 'string' && /^[1-9][0-9]{0,4}$/.test(query.page) && Number(query.page) <= maxPage
    ? Number(query.page) : 1
  return { kind, q, media, sort, page }
}

export function communityRouteQuery({ kind, q, media, sort, page }) {
  return {
    ...(kind !== 'lists' ? { kind } : {}),
    ...(q ? { q } : {}),
    ...(media ? { media } : {}),
    ...(sort !== (q ? 'relevance' : 'newest') ? { sort } : {}),
    ...(page > 1 ? { page: String(page) } : {}),
  }
}

export async function getCommunityPage({ kind, q, media, sort, page }) {
  const params = new URLSearchParams({ kind, q, media, sort, page })
  const result = await request(`/api/v1/community?${params}`, {
    credentials: 'omit', redirect: 'error', cache: 'no-store', handleUnauthorized: false, timeoutMs: 11000,
  })
  if (!Array.isArray(result?.items) || typeof result.tierListsEnabled !== 'boolean'
    || (result.nextPage !== null && (result.nextPage !== page + 1 || result.nextPage > maxPage))
    || result.items.some(item => kind === 'people'
      ? !normalizeUsername(item?.username) || !item.counts
      : !normalizeUsername(item?.owner?.username) || !isShareToken(item.shareToken)
        || !Array.isArray(item.artwork) || !Array.isArray(item.tierColors))) {
    throw new ApiError('Invalid Community response.', 0, 'invalid_response')
  }
  return result
}
