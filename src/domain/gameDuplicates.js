function normalized(value) {
  return typeof value === 'string' ? value.normalize('NFKC').trim().toLowerCase().replace(/\s+/gu, ' ') : ''
}

const platform = value => {
  const name = normalized(value)
  return name === 'pc (microsoft windows)' ? 'pc' : name
}

function gameFacts(media) {
  const date = media.releaseDate ?? media.details?.releaseDate
  const year = String(media.releaseYear ?? (typeof date === 'string' ? date.slice(0, 4) : ''))
  const platforms = media.platforms ?? media.details?.platforms
  return {
    title: normalized(media.title),
    year: /^\d{4}$/.test(year) ? year : '',
    platforms: Array.isArray(platforms) ? platforms.map(platform).filter(Boolean) : [],
  }
}

export function possibleGameMatches(media, entries) {
  if (media.mediaType !== 'game' || !['igdb', 'rawg'].includes(media.source)) return []
  const otherSource = media.source === 'igdb' ? 'rawg' : 'igdb'
  const selected = gameFacts(media)
  if (!selected.title || !selected.year || !selected.platforms.length) return []
  return entries.filter(({ media: other }) => {
    if (other.mediaType !== 'game' || other.source !== otherSource) return false
    const existing = gameFacts(other)
    return existing.title === selected.title && existing.year === selected.year
      && existing.platforms.some(name => selected.platforms.includes(name))
  })
}
