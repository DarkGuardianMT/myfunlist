import { TIER_LIST_COVER } from '../domain/tierLists.js'

export const MAX_ORIGINAL_MIB = 10
export const MAX_ORIGINAL_BYTES = MAX_ORIGINAL_MIB * 1024 * 1024
const MAX_PIXELS = 16_000_000
const MAX_EDGE = 8192
const MAX_SECTIONS = 4096
const ASPECT = TIER_LIST_COVER.width / TIER_LIST_COVER.height

const malformed = () => new Error('Choose a valid static JPEG, PNG or WebP image.')
const animated = () => new Error('Choose a still image. Animated PNG and WebP files are unsupported.')

function dimensions(width, height) {
  if (!width || !height) throw malformed()
  if (width > MAX_EDGE || height > MAX_EDGE || width * height > MAX_PIXELS) {
    throw new Error('This image is too large to decode. Choose one up to 16 megapixels and 8192 pixels per side.')
  }
  return { width, height }
}

const crcTable = Uint32Array.from({ length: 256 }, (_, value) => {
  for (let bit = 0; bit < 8; bit++) value = (value >>> 1) ^ (value & 1 ? 0xedb88320 : 0)
  return value
})

function crc32(view, start, end) {
  let crc = 0xffffffff
  for (let byte = start; byte < end; byte++) crc = (crc >>> 8) ^ crcTable[(crc ^ view.getUint8(byte)) & 255]
  return (crc ^ 0xffffffff) >>> 0
}

function pngDimensions(view) {
  if (view.byteLength < 45 || view.getUint32(4) !== 0x0d0a1a0a
    || view.getUint32(8) !== 13 || view.getUint32(12) !== 0x49484452) throw malformed()
  const size = dimensions(view.getUint32(16), view.getUint32(20))
  let hasPixels = false
  let dataEnded = false
  for (let offset = 8, count = 0; offset + 12 <= view.byteLength && count < MAX_SECTIONS; count++) {
    const length = view.getUint32(offset)
    const type = view.getUint32(offset + 4)
    const end = offset + 8 + length
    if (end + 4 > view.byteLength) throw malformed()
    if ([0x6163544c, 0x6663544c, 0x66644154].includes(type)) throw animated()
    if (type === 0x49484452 && offset !== 8) throw malformed()
    if (crc32(view, offset + 4, end) !== view.getUint32(end)) throw malformed()
    if (type === 0x49444154) {
      if (dataEnded) throw malformed()
      hasPixels = true
    } else if (type === 0x49454e44) {
      if (hasPixels && length === 0 && end + 4 === view.byteLength) return size
      throw malformed()
    } else if (hasPixels) dataEnded = true
    offset = end + 4
  }
  throw malformed()
}

function jpegDimensions(view) {
  if (view.getUint16(view.byteLength - 2) !== 0xffd9) throw malformed()
  let size
  for (let offset = 2, count = 0; offset + 4 <= view.byteLength && count < MAX_SECTIONS; count++) {
    if (view.getUint8(offset++) !== 0xff) throw malformed()
    while (offset + 3 <= view.byteLength && view.getUint8(offset) === 0xff) offset++
    if (offset + 3 > view.byteLength) throw malformed()
    const marker = view.getUint8(offset++)
    const length = view.getUint16(offset)
    if (length < 2 || offset + length > view.byteLength - 2) throw malformed()
    if (marker === 0xda && size && length >= 6) return size
    if (marker >= 0xc0 && marker <= 0xcf && ![0xc4, 0xc8, 0xcc].includes(marker)) {
      if (size || length < 8) throw malformed()
      size = dimensions(view.getUint16(offset + 5), view.getUint16(offset + 3))
    }
    offset += length
  }
  throw malformed()
}

function uint24(view, offset) {
  return view.getUint8(offset) + 256 * view.getUint16(offset + 1, true)
}

function webpDimensions(view) {
  if (view.byteLength < 20 || view.getUint32(8) !== 0x57454250
    || view.getUint32(4, true) + 8 !== view.byteLength) throw malformed()
  let canvas
  let size
  let offset = 12
  for (let count = 0; offset + 8 <= view.byteLength && count < MAX_SECTIONS; count++) {
    const type = view.getUint32(offset)
    const length = view.getUint32(offset + 4, true)
    const start = offset + 8
    const end = start + length + (length % 2)
    if (end > view.byteLength) throw malformed()
    if (type === 0x414e494d || type === 0x414e4d46) throw animated()
    if (type === 0x56503858) {
      if (offset !== 12 || length !== 10) throw malformed()
      if (view.getUint8(start) & 2) throw animated()
      canvas = dimensions(uint24(view, start + 4) + 1, uint24(view, start + 7) + 1)
    } else if (type === 0x5650384c) {
      if (size || length < 5 || view.getUint8(start) !== 0x2f) throw malformed()
      const header = view.getUint32(start + 1, true)
      size = dimensions((header & 0x3fff) + 1, ((header >>> 14) & 0x3fff) + 1)
    } else if (type === 0x56503820) {
      if (size || length < 10 || (view.getUint8(start) & 1) !== 0 || uint24(view, start + 3) !== 0x2a019d) throw malformed()
      size = dimensions(view.getUint16(start + 6, true) & 0x3fff, view.getUint16(start + 8, true) & 0x3fff)
    }
    offset = end
  }
  if (offset !== view.byteLength || !size || (canvas && (size.width !== canvas.width || size.height !== canvas.height))) throw malformed()
  return size
}

export function inspectCoverSource(buffer) {
  const view = new DataView(buffer)
  if (view.byteLength < 12 || view.byteLength > MAX_ORIGINAL_BYTES) throw malformed()
  const signature = view.getUint32(0)
  if (signature === 0x89504e47) return { type: 'image/png', ...pngDimensions(view) }
  if (signature >>> 8 === 0xffd8ff) return { type: 'image/jpeg', ...jpegDimensions(view) }
  if (signature === 0x52494646) return { type: 'image/webp', ...webpDimensions(view) }
  throw malformed()
}

export async function decodeCoverSource(file, signal) {
  if (file.size > MAX_ORIGINAL_BYTES) throw new Error(`Choose an image up to ${MAX_ORIGINAL_MIB} MiB.`)
  const buffer = await file.arrayBuffer()
  signal.throwIfAborted()
  const { type } = inspectCoverSource(buffer)
  if (file.type && file.type !== type) throw malformed()
  let image
  try {
    image = await createImageBitmap(file.slice(0, file.size, type))
    signal.throwIfAborted()
    dimensions(image.width, image.height)
    return image
  } catch (error) {
    image?.close()
    signal.throwIfAborted()
    if (image) throw error
    throw new Error('This image could not be decoded. Try a different file.')
  }
}

export function coverCrop(image, { zoom, horizontal, vertical }) {
  const width = Math.min(image.width, image.height * ASPECT) * 100 / zoom
  const height = width / ASPECT
  const rangeX = Math.max(0, image.width - width)
  const rangeY = Math.max(0, image.height - height)
  return { width, height, rangeX, rangeY, x: rangeX * horizontal / 100, y: rangeY * vertical / 100 }
}

export function drawCoverCrop(canvas, image, crop) {
  const context = canvas.getContext('2d')
  context.clearRect(0, 0, canvas.width, canvas.height)
  context.drawImage(image, crop.x, crop.y, crop.width, crop.height, 0, 0, canvas.width, canvas.height)
}

export async function encodeCoverCrop(image, crop, signal) {
  const output = document.createElement('canvas')
  output.width = TIER_LIST_COVER.width
  output.height = TIER_LIST_COVER.height
  const reduced = document.createElement('canvas')
  for (const scale of [1, 0.75, 0.5, 0.32]) {
    signal.throwIfAborted()
    if (scale === 1) {
      drawCoverCrop(output, image, crop)
    } else {
      reduced.width = Math.round(output.width * scale)
      reduced.height = Math.round(output.height * scale)
      drawCoverCrop(reduced, image, crop)
      const context = output.getContext('2d')
      context.clearRect(0, 0, output.width, output.height)
      context.imageSmoothingEnabled = false
      context.drawImage(reduced, 0, 0, output.width, output.height)
    }
    const png = await new Promise(resolve => output.toBlob(resolve, 'image/png'))
    signal.throwIfAborted()
    if (png?.type === 'image/png' && png.size <= TIER_LIST_COVER.maxBytes) return png
  }
  throw new Error('This crop could not fit within 1 MiB. Choose a simpler image or zoom in and try again.')
}
