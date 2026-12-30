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
  if (['resource_limit', 'cover_limit', 'invalid_csrf'].includes(error.code)) return error.message
  return fallback
}

let csrfToken = null
let csrfPromise = null
let csrfVersion = 0
let authEpoch = 0
let sessionExpired = null
let getAccountId = null

export function setAccountIdSource(source) {
  getAccountId = source
}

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
        if (version !== csrfVersion) return null
        csrfToken = data.csrfToken
        return csrfToken
      })
      .finally(() => { if (version === csrfVersion) csrfPromise = null })
  }
  return csrfPromise
}

export async function request(path, options = {}) {
  const { method = 'GET', body, handleUnauthorized = true, timeoutMs = 0, isCurrent, idempotencyKey,
    headers: extraHeaders, credentials = 'same-origin', redirect, cache, rawBody, signal,
    accountId = handleUnauthorized ? getAccountId?.() : undefined, responseType, referrerPolicy } = options
  const requestEpoch = authEpoch
  const staleError = () => new ApiError('Request context changed.', 0, 'stale_request')
  if (signal?.aborted) throw staleError()
  const headers = { Accept: 'application/json', ...extraHeaders }
  for (const name of Object.keys(headers)) {
    if (name.toLowerCase() === 'x-account-id') delete headers[name]
  }
  if (accountId != null && credentials !== 'omit') headers['X-Account-Id'] = accountId
  if (body !== undefined) headers['Content-Type'] = 'application/json'
  if (idempotencyKey !== undefined) headers['Idempotency-Key'] = idempotencyKey
  let tokenVersion
  if (!['GET', 'HEAD'].includes(method)) {
    const token = csrfToken || await refreshCsrfToken(timeoutMs || 11000)
    if (!token || token !== csrfToken) throw staleError()
    headers['X-CSRF-Token'] = token
    tokenVersion = csrfVersion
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
    if (accountId != null && requestEpoch !== authEpoch) throw staleError()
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
        ...(referrerPolicy ? { referrerPolicy } : {}),
        ...(rawBody !== undefined ? { body: rawBody } : body === undefined ? {} : { body: JSON.stringify(body) }),
        ...(fetchSignal ? { signal: fetchSignal } : {}),
      })
    } catch {
      checkCancellation()
      throw new ApiError('Could not connect to the server. Please try again.', 0, 'network_error')
    }

    checkCancellation()
    if (response.status === 204) return null
    if (response.ok && responseType === 'png') {
      let blob
      try {
        if (response.headers.get('Content-Type') === 'image/png') blob = await response.blob()
      } catch {
        checkCancellation()
      }
      checkCancellation()
      if (!blob) throw new ApiError('The server returned an invalid image.', response.status, 'invalid_response')
      return blob
    }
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
      const invalidCsrf = response.status === 403 && error?.code === 'invalid_csrf'
      if (invalidCsrf && tokenVersion === csrfVersion && headers['X-CSRF-Token'] === csrfToken) clearCsrfToken()
      const apiError = new ApiError(
        invalidCsrf ? 'Your session changed. Please try again.'
          : typeof error?.message === 'string' ? error.message : 'The request failed.',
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
