import { ApiError, request } from './apiClient.js'
import { isBoardId } from '../domain/tierLists.js'

const SHARE_VISIBILITIES = ['private', 'unlisted', 'public']
const kinds = ['lists', 'tier-lists']
const tokenPattern = /^[a-f0-9]{64}$/
const invalid = () => new ApiError('Invalid list sharing response.', 0, 'invalid_response')

export const isShareToken = token => typeof token === 'string' && token.length === 64 && tokenPattern.test(token)

async function sharingSettings(kind, id, options) {
  if (!kinds.includes(kind) || !isBoardId(id)) throw invalid()
  const state = await request(`/api/v1/list-sharing/${kind}/${id}`, { timeoutMs: 11000, ...options })
  if (!SHARE_VISIBILITIES.includes(state?.visibility)
    || (state.visibility === 'private' ? state.shareToken !== null : !isShareToken(state.shareToken))) throw invalid()
  return state
}

export const getSharingSettings = (kind, id, isCurrent) => sharingSettings(kind, id, { isCurrent })
export const updateSharingSettings = (kind, id, visibility, replaceLink, isCurrent) => sharingSettings(kind, id, {
  method: 'PUT', body: { visibility, replaceLink }, isCurrent,
})

export async function getSharedList(kind, token) {
  if (!kinds.includes(kind) || !isShareToken(token)) throw new ApiError('List not found.', 404, 'list_not_found')
  const list = await request(`/api/v1/shared/${kind}`, {
    headers: { 'X-List-Share-Token': token }, credentials: 'omit', redirect: 'error', handleUnauthorized: false, timeoutMs: 11000,
  })
  if (!['unlisted', 'public'].includes(list?.visibility) || typeof list.title !== 'string'
    || (kind === 'lists' ? !Array.isArray(list.items)
      : !Array.isArray(list.tiers) || !Array.isArray(list.unranked) || list.tiers.some(tier => !Array.isArray(tier?.items)))) {
    throw invalid()
  }
  return list
}
