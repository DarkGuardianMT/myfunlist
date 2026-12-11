export class ApiError extends Error {
  constructor(message, status = 0, code = 'request_failed', fields = null) {
    super(message)
    this.name = 'ApiError'
    this.status = status
    this.code = code
    this.fields = fields
  }
}

export function rateLimitMessage(error, noun = 'requests') {
  const seconds = error.retryAfter
  const wait = seconds >= 3600 ? Math.ceil(seconds / 3600) + ' hr'
    : seconds >= 60 ? Math.ceil(seconds / 60) + ' min' : seconds + ' sec'
  const reason = error.code === 'provider_capacity' ? 'The provider is busy.' : 'Too many ' + noun + '.'
  return reason + (seconds > 0 ? ' Try again in ' + wait + '.' : ' Try again later.')
}

export function resourceErrorMessage(error, fallback) {
  if (['rate_limited', 'provider_capacity'].includes(error.code)) return rateLimitMessage(error)
  if (error.code === 'resource_limit' || error.code === 'cover_limit') return error.message
  return fallback
}

let csrfToken = null
let csrfPromise = null
let csrfVersion = 0
let authEpoch = 0
let sessionExpired = null

export function setSessionExpiredHandler(handler) {
  sessionExpired = handler
}

export function advanceAuthEpoch() {
  authEpoch++
}

export function getAuthEpoch() {
  return authEpoch
}

export function clearCsrfToken() {
  csrfVersion++
  csrfToken = null
  csrfPromise = null
}

export async function refreshCsrfToken(timeoutMs = 11000) {
  if (!csrfPromise) {
    clearCsrfToken()
    const version = csrfVersion
    csrfPromise = request('/api/v1/auth/csrf', { handleUnauthorized: false, timeoutMs })
      .then((data) => {
        if (typeof data?.csrfToken !== 'string' || !data.csrfToken) {
          throw new ApiError('Invalid CSRF response.', 0, 'invalid_response')
        }
        if (version === csrfVersion) csrfToken = data.csrfToken
        return csrfToken
      })
      .finally(() => { if (version === csrfVersion) csrfPromise = null })
  }
  return csrfPromise
}

export async function request(path, options = {}) {
  const { method = 'GET', body, handleUnauthorized = true, timeoutMs = 0, isCurrent, idempotencyKey,
    headers: extraHeaders, credentials = 'same-origin', redirect, cache, rawBody, signal } = options
  const requestEpoch = authEpoch
  const staleError = () => new ApiError('Request context changed.', 0, 'stale_request')
  if (signal?.aborted) throw staleError()
  const headers = { Accept: 'application/json', ...extraHeaders }
  if (body !== undefined) headers['Content-Type'] = 'application/json'
  if (idempotencyKey !== undefined) headers['Idempotency-Key'] = idempotencyKey
  if (!['GET', 'HEAD'].includes(method)) {
    headers['X-CSRF-Token'] = csrfToken || await refreshCsrfToken(timeoutMs || 11000)
  }
  if (requestEpoch !== authEpoch) {
    throw new ApiError('Account changed during request.', 0, 'stale_request')
  }
  if (signal?.aborted || (isCurrent && !isCurrent())) throw staleError()

  const controller = timeoutMs > 0 ? new AbortController() : null
  const fetchSignal = signal && controller ? AbortSignal.any([signal, controller.signal]) : (signal ?? controller?.signal)
  const timer = controller ? setTimeout(() => controller.abort(), timeoutMs) : null
  const timeoutError = () => new ApiError('The request timed out. Please try again.', 0, 'request_timeout')
  function checkCancellation() {
    if (signal?.aborted) throw staleError()
    if (controller?.signal.aborted) throw timeoutError()
  }
  try {
    let response
    try {
      response = await fetch(path, {
        method,
        headers,
        credentials,
        ...(redirect ? { redirect } : {}),
        ...(cache ? { cache } : {}),
        ...(rawBody !== undefined ? { body: rawBody } : body === undefined ? {} : { body: JSON.stringify(body) }),
        ...(fetchSignal ? { signal: fetchSignal } : {}),
      })
    } catch {
      checkCancellation()
      throw new ApiError('Could not connect to the server. Please try again.', 0, 'network_error')
    }

    checkCancellation()
    if (response.status === 204) return null
    let payload
    try {
      payload = await response.json()
    } catch {
      checkCancellation()
      if (response.status === 401 && handleUnauthorized && requestEpoch === authEpoch) {
        sessionExpired?.()
      }
      throw new ApiError('The server returned an unreadable response.', response.status, 'invalid_response')
    }
    checkCancellation()
    if (!response.ok) {
      const error = payload?.error
      const apiError = new ApiError(
        typeof error?.message === 'string' ? error.message : 'The request failed.',
        response.status,
        typeof error?.code === 'string' ? error.code : 'request_failed',
        error?.fields ?? null,
      )
      const retryAfter = response.headers?.get?.('Retry-After')
      if (typeof retryAfter === 'string' && /^[0-9]{1,5}$/.test(retryAfter)) {
        apiError.retryAfter = Math.min(86400, Math.max(1, Number(retryAfter)))
      }
      if (response.status === 401 && handleUnauthorized && requestEpoch === authEpoch) {
        sessionExpired?.()
      }
      throw apiError
    }
    if (!payload || !Object.hasOwn(payload, 'data')) {
      throw new ApiError('The server returned an invalid response.', response.status, 'invalid_response')
    }
    return payload.data
  } finally {
    if (timer !== null) clearTimeout(timer)
  }
}
