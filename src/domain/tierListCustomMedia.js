import { getMediaKey } from './mediaIdentity.js'

export const CUSTOM_MEDIA_SOURCE = 'custom'
export const CUSTOM_MEDIA_TITLE_LIMIT = 200
export const CUSTOM_MEDIA_TYPES = { movie: 'Movie', tv: 'TV', book: 'Book', game: 'Game' }
export const CUSTOM_COVER_LIMIT = 2048
const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$(?![\s\S])/
const hostname = /^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i
const localSuffix = /(?:^|\.)(?:localhost|local|internal|lan|home|onion)$/i

export function isCustomTierMedia(media) {
  return media?.source === CUSTOM_MEDIA_SOURCE && typeof media.mediaType === 'string' && Object.hasOwn(CUSTOM_MEDIA_TYPES, media.mediaType)
    && typeof media.sourceId === 'string' && uuid.test(media.sourceId)
}

export function tierMediaKey(media) {
  if (media?.source === CUSTOM_MEDIA_SOURCE) return isCustomTierMedia(media) ? 'custom:' + media.sourceId : null
  return getMediaKey(media)
}

export function customCover(value) {
  if (typeof value !== 'string' || value.length > CUSTOM_COVER_LIMIT
    || /[^\x21-\x7e]|[\\<>"`]|%(?![0-9a-f]{2})/i.test(value)) return null
  const authority = /^https:\/\/([^/?#]+)/i.exec(value)?.[1]
  if (!authority) return null
  const host = authority.replace(/:443$/, '')
  return host.length <= 253 && hostname.test(host) && !localSuffix.test(host) ? value : null
}

export function validateCustomMedia(fields, allowedTypes) {
  const title = fields.title.trim()
  const year = fields.year === '' ? null : Number(fields.year)
  const artworkImage = fields.artworkImage === '' ? null : customCover(fields.artworkImage)
  const errors = {}
  if (!title || [...title].length > CUSTOM_MEDIA_TITLE_LIMIT || /\p{C}/u.test(fields.title)) {
    errors.title = 'Enter a title of 1 to 200 characters.'
  }
  if (!allowedTypes.includes(fields.mediaType)) errors.mediaType = 'Select a media type allowed on this board.'
  if (year !== null && (!/^\d{1,4}$/.test(fields.year) || year < 1 || year > 9999)) {
    errors.year = 'Enter a whole year from 1 to 9999.'
  }
  if (fields.artworkImage && !artworkImage) errors.artworkImage = 'Enter an HTTPS image URL on a public hostname.'
  return { errors, media: { source: CUSTOM_MEDIA_SOURCE, title, mediaType: fields.mediaType, year, artworkImage } }
}

export function customMediaCard(value) {
  if (!isCustomTierMedia(value) || typeof value.title !== 'string'
    || (value.artworkImage !== null && typeof value.artworkImage !== 'string')
    || (value.year !== null && !Number.isInteger(value.year))) return null
  const { errors, media } = validateCustomMedia({
    ...value, year: value.year === null ? '' : String(value.year), artworkImage: value.artworkImage ?? '',
  }, [value.mediaType])
  if (Object.keys(errors).length) return null
  return {
    source: CUSTOM_MEDIA_SOURCE, mediaType: media.mediaType, sourceId: value.sourceId,
    title: media.title, year: media.year, artworkImage: media.artworkImage,
  }
}
