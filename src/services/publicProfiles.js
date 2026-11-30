import { ApiError, request } from './apiClient.js'
import { isShareToken } from './listSharing.js'

export const tierProfilesEnabled = import.meta.env?.VITE_TIER_LISTS_ENABLED === 'true'
const readOptions = { cache: 'no-store', timeoutMs: 11000 }
const usernamePattern = /^[A-Za-z0-9_]{3,30}$/
const reservedNames = new Set(['admin', 'administrator', 'support', 'system', 'myfunlist'])

export function normalizeUsername(input) {
  const name = typeof input === 'string' && usernamePattern.test(input) ? input.toLowerCase() : ''
  return reservedNames.has(name) ? '' : name
}

export function avatarImage(input) {
  if (typeof input !== 'string' || input.length > 2048 || /[^\x21-\x7e]|\\/.test(input)
    || !/^https:\/\/[a-z0-9.-]+(?::[0-9]+)?(?:[/?#]|$)/i.test(input)) return ''
  try {
    const host = new URL(input).hostname.replace(/\.$/, '')
    const domain = /^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/
    const local = /(?:^|\.)(?:localhost|local|localdomain|internal|lan|home|corp|home\.arpa)$/
    return domain.test(host) && !local.test(host) ? input : ''
  } catch {
    return ''
  }
}

export const getProfileSettings = () => request('/api/v1/profile', readOptions)
export const checkUsername = username => request(`/api/v1/profile/username-availability?${new URLSearchParams({ username })}`, readOptions)

async function getProfilePage(path, kind, after, options) {
  const query = new URLSearchParams({ kind })
  if (after) query.set('after', after)
  const page = await request(`${path}?${query}`, { ...readOptions, ...options })
  if (!page?.profile || !page.counts || !Array.isArray(page.items)
    || page.items.some(item => !item || !isShareToken(item.shareToken) || !Array.isArray(item.artwork)
      || !Array.isArray(item.tierColors))) {
    throw new ApiError('Invalid profile response.', 0, 'invalid_response')
  }
  return page
}

export const getProfilePreview = (kind, after) => getProfilePage('/api/v1/profile/preview', kind, after)
export function getPublicProfile(username, kind, after) {
  const normalized = normalizeUsername(username)
  if (!normalized) throw new ApiError('Profile not found.', 404, 'profile_not_found')
  return getProfilePage(`/api/v1/public-profiles/${normalized}`, kind, after, {
    credentials: 'omit', redirect: 'error', handleUnauthorized: false,
  })
}
