const BURST_MS = 10_000
const WINDOW_MS = 60_000
const PREVIEW_LIMIT = 2
const TMDB_START_LIMIT = 4

export const isTmdbSearch = type => type === 'movie' || type === 'tv'

export function createDiscoverSearchBudget(now = () => Date.now()) {
  const tmdbStarts = []
  const previewStarts = []
  const cooldowns = new Map()
  let previewInFlight = false
  let previewPausedUntil = 0

  const provider = type => isTmdbSearch(type) ? 'tmdb' : type === 'igdb' ? 'igdb' : 'rawg'

  function cooldown(type) {
    const shared = cooldowns.get('discover')
    const scoped = cooldowns.get(provider(type))
    const wait = (shared?.until ?? 0) >= (scoped?.until ?? 0) ? shared : scoped
    if (wait && wait.until > now()) return { error: wait.error, seconds: Math.ceil((wait.until - now()) / 1000) }
  }

  function canPreview(type) {
    const time = now()
    return isTmdbSearch(type) && !previewInFlight && time >= previewPausedUntil && !cooldown(type)
      && time - (tmdbStarts.at(-1) ?? -Infinity) >= BURST_MS
      && tmdbStarts.filter(start => time - start < WINDOW_MS).length < TMDB_START_LIMIT
      && previewStarts.filter(start => time - start < WINDOW_MS).length < PREVIEW_LIMIT
  }

  function start(type, preview) {
    if (!isTmdbSearch(type)) return
    // Reserveer ruimte in zowel het korte als het lange gastvenster voor bewuste zoekacties.
    tmdbStarts.push(now())
    if (tmdbStarts.length > TMDB_START_LIMIT) tmdbStarts.shift()
    if (preview) {
      previewInFlight = true
      previewStarts.push(tmdbStarts.at(-1))
      if (previewStarts.length > PREVIEW_LIMIT) previewStarts.shift()
    }
  }

  function failed(type, error, preview) {
    if (type !== 'game' && type !== 'igdb' && !isTmdbSearch(type)) return
    if (preview || isTmdbSearch(type) && error.status === 429 && !error.retryAfter) {
      previewPausedUntil = Math.max(previewPausedUntil, now() + WINDOW_MS)
    }
    if (!error.retryAfter) return
    const scope = error.code === 'rate_limited' ? 'discover' : provider(type)
    const until = now() + error.retryAfter * 1000
    if (until > (cooldowns.get(scope)?.until ?? 0)) cooldowns.set(scope, { until, error })
  }

  function finishPreview() {
    previewInFlight = false
  }

  return { canPreview, start, failed, finishPreview, cooldown }
}
