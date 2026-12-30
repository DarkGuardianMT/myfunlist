export function isIgdbId(id) {
  return typeof id === 'string' && /^[1-9][0-9]{0,9}$/.test(id) && Number(id) <= 2147483647
}

export function isIgdbCover(url, detail = false) {
  if (typeof url !== 'string') return false
  const match = /^https:\/\/images\.igdb\.com\/igdb\/image\/upload\/t_cover_big(_2x)?\/[A-Za-z0-9_-]{1,128}\.jpg$/.exec(url)
  return Boolean(match && (detail || !match[1]))
}

export function usesIgdbHost(url) {
  try {
    return new URL(url).hostname.replace(/\.$/, '') === 'images.igdb.com'
  } catch {
    return false
  }
}

export function mediaArtwork(media) {
  const url = media.coverImage || media.posterImage || media.artworkImage
  if (media.source === 'igdb') return isIgdbCover(url) ? url : null
  return url && usesIgdbHost(url) ? null : url
}

export function gameVariant(media) {
  if (media.source !== 'igdb') return ''
  return [media.gameType, media.versionTitle].filter(Boolean).join(' · ')
}

export function gameSourceLabel(media) {
  if (media.mediaType !== 'game') return ''
  if (media.source === 'rawg') return 'RAWG'
  return media.source === 'igdb' ? 'IGDB' : ''
}

export function gameRelations(media) {
  if (media.source !== 'igdb') return ''
  const { parentGameTitle, versionParentTitle } = media
  return [
    parentGameTitle && `Parent game: ${parentGameTitle}`,
    versionParentTitle && versionParentTitle !== parentGameTitle && `Version of: ${versionParentTitle}`,
  ].filter(Boolean).join(' · ')
}
