import { lanes } from '../../prototypes/tier-lists/board.js'
import { CUSTOM_MEDIA_SOURCE, CUSTOM_MEDIA_TYPES } from '../domain/tierListCustomMedia.js'

const WIDTH = 1280
const MARGIN = 32
const LANE_WIDTH = WIDTH - 2 * MARGIN
const RAIL_WIDTH = 170
const INSET = 18
const GAP = 14
const COLUMNS = 7
const COVER_WIDTH = (LANE_WIDTH - RAIL_WIDTH - 2 * INSET - (COLUMNS - 1) * GAP) / COLUMNS
const COVER_HEIGHT = Math.round(COVER_WIDTH * 1.5)
const MAX_HEIGHT = 8192
const COVER_DEADLINE = 6500
const COVER_CONCURRENCY = 8
const graphemes = typeof Intl.Segmenter === 'function' ? new Intl.Segmenter(undefined, { granularity: 'grapheme' }) : null

function wrapText(context, text, width) {
  const lines = []
  let line = ''
  const fits = value => context.measureText(value).width <= width
  for (const word of text.trim().split(/\s+/).filter(Boolean)) {
    const joined = line ? line + ' ' + word : word
    if (fits(joined)) {
      line = joined
      continue
    }
    if (line) lines.push(line)
    line = ''
    if (fits(word)) {
      line = word
      continue
    }
    for (const glyph of graphemes ? Array.from(graphemes.segment(word), part => part.segment) : word) {
      if (line && !fits(line + glyph)) {
        lines.push(line)
        line = ''
      }
      line += glyph
    }
  }
  if (line) lines.push(line)
  return lines
}

function layoutBoard(context, board, root) {
  const style = getComputedStyle(root)
  const value = name => style.getPropertyValue(name).trim()
  const colors = {
    background: value('--color-bg'), surface: value('--color-surface'), border: value('--color-border'),
    text: value('--color-text'), muted: value('--color-text-muted'),
    artwork: value('--color-artwork') || value('--color-surface-soft'),
  }
  const fontFamily = value('--font-body') || 'sans-serif'
  const paragraph = (text, width, size, lineHeight, weight) => {
    const font = `${weight} ${size}px ${fontFamily}`
    context.font = font
    const lines = wrapText(context, text, width)
    return { font, lines, lineHeight, height: lines.length * lineHeight }
  }
  const accents = new Map(Array.from(root.querySelectorAll('.tier-lane'), element => [
    element.dataset.lane, getComputedStyle(element).getPropertyValue('--tier-color').trim(),
  ]))
  const title = board.title.trim() || 'Untitled tier list'
  const heading = paragraph(title, LANE_WIDTH, 42, 52, 700)
  const description = paragraph(board.description ?? '', LANE_WIDTH, 20, 28, 400)
  let y = MARGIN + heading.height + (description.height ? description.height + 8 : 0) + 24
  const ranks = lanes(board).map(lane => {
    const top = y
    const label = paragraph(lane.name.trim() || 'Unnamed tier', RAIL_WIDTH - 2 * INSET, 24, 31, 700)
    const count = paragraph(`${lane.items.length} ${lane.items.length === 1 ? 'item' : 'items'}`, RAIL_WIDTH - 2 * INSET, 15, 20, 400)
    const cards = []
    let rowY = top + INSET
    for (let index = 0; index < lane.items.length; index += COLUMNS) {
      const row = lane.items.slice(index, index + COLUMNS).map((item, column) => {
        const name = paragraph(item.title, COVER_WIDTH, 17, 22, 650)
        const tags = [CUSTOM_MEDIA_TYPES[item.mediaType], item.source === CUSTOM_MEDIA_SOURCE ? 'Custom' : null, item.year]
        const metadata = paragraph(tags.filter(Boolean).join(' · '), COVER_WIDTH, 14, 19, 400)
        return { x: MARGIN + RAIL_WIDTH + INSET + column * (COVER_WIDTH + GAP), y: rowY,
          artworkImage: item.artworkImage, name, metadata }
      })
      cards.push(...row)
      rowY += COVER_HEIGHT + 13 + GAP + Math.max(...row.map(card => card.name.height + card.metadata.height))
    }
    const height = Math.max(84, rowY - top - GAP + INSET, label.height + count.height + INSET * 2 + 6)
    y += height + GAP
    return { top, height, accent: accents.get(lane.id) || colors.border, label, count, cards }
  })
  return { title, heading, description, ranks, colors, height: y - GAP + MARGIN }
}

function roundBox(context, x, y, width, height, radius) {
  context.beginPath()
  context.roundRect(x, y, width, height, radius)
}

function paintText(context, paragraph, x, y, color) {
  context.font = paragraph.font
  context.fillStyle = color
  paragraph.lines.forEach((line, index) => context.fillText(line, x, y + index * paragraph.lineHeight))
}

function paintCover(context, card, colors, image) {
  context.save()
  try {
    roundBox(context, card.x, card.y, COVER_WIDTH, COVER_HEIGHT, 9)
    context.clip()
    context.fillStyle = colors.artwork
    context.fillRect(card.x, card.y, COVER_WIDTH, COVER_HEIGHT)
    if (image?.naturalWidth && image.naturalHeight) {
      const scale = Math.min(COVER_WIDTH / image.naturalWidth, COVER_HEIGHT / image.naturalHeight)
      const width = image.naturalWidth * scale
      const height = image.naturalHeight * scale
      context.drawImage(image, card.x + (COVER_WIDTH - width) / 2, card.y + (COVER_HEIGHT - height) / 2, width, height)
    } else {
      context.font = '500 14px system-ui, sans-serif'
      context.textAlign = 'center'
      context.fillStyle = colors.muted
      context.fillText('No cover', card.x + COVER_WIDTH / 2, card.y + COVER_HEIGHT / 2 - 7)
    }
  } finally {
    context.restore()
  }
}

function paintBoard(context, layout) {
  const { colors, heading, description, ranks, height } = layout
  context.textBaseline = 'top'
  context.fillStyle = colors.background
  context.fillRect(0, 0, WIDTH, height)
  paintText(context, heading, MARGIN, MARGIN, colors.text)
  paintText(context, description, MARGIN, MARGIN + heading.height + 8, colors.muted)

  for (const rank of ranks) {
    roundBox(context, MARGIN, rank.top, LANE_WIDTH, rank.height, 12)
    context.fillStyle = colors.surface
    context.fill()
    context.save()
    context.clip()
    context.fillStyle = rank.accent
    context.globalAlpha = 0.17
    context.fillRect(MARGIN, rank.top, RAIL_WIDTH, rank.height)
    context.globalAlpha = 1
    context.fillRect(MARGIN, rank.top, 7, rank.height)
    context.restore()
    context.strokeStyle = colors.border
    context.stroke()
    paintText(context, rank.label, MARGIN + INSET, rank.top + INSET, colors.text)
    paintText(context, rank.count, MARGIN + INSET, rank.top + INSET + rank.label.height + 6, colors.muted)
    for (const card of rank.cards) {
      paintCover(context, card, colors)
      const textTop = card.y + COVER_HEIGHT + 8
      paintText(context, card.name, card.x, textTop, colors.text)
      paintText(context, card.metadata, card.x, textTop + card.name.height + 5, colors.muted)
    }
  }
}

function loadCover(url, signal) {
  return new Promise(resolve => {
    const image = new Image()
    const settle = result => {
      signal.removeEventListener('abort', stop)
      image.onload = image.onerror = null
      if (!result) image.removeAttribute('src')
      resolve(result)
    }
    const stop = () => settle(null)
    if (signal.aborted) return stop()
    signal.addEventListener('abort', stop, { once: true })
    // Alleen afbeeldingen met CORS-toestemming kunnen veilig naar de PNG worden geschreven.
    image.crossOrigin = 'anonymous'
    image.referrerPolicy = 'no-referrer'
    image.onload = () => settle(image)
    image.onerror = stop
    image.src = url
  })
}

async function paintAvailableCovers(context, layout, signal) {
  const groups = new Map()
  for (const rank of layout.ranks) {
    for (const card of rank.cards) {
      if (!card.artworkImage) continue
      const cards = groups.get(card.artworkImage) ?? []
      cards.push(card)
      groups.set(card.artworkImage, cards)
    }
  }
  const deadline = new AbortController()
  const stop = () => deadline.abort()
  const timer = setTimeout(stop, COVER_DEADLINE)
  signal.addEventListener('abort', stop, { once: true })
  const covers = groups.entries()
  async function paintNext() {
    for (const [url, cards] of covers) {
      if (deadline.signal.aborted) return
      const image = await loadCover(url, deadline.signal)
      if (!image) continue
      for (const card of cards) {
        try { paintCover(context, card, layout.colors, image) }
        catch { paintCover(context, card, layout.colors) }
      }
    }
  }
  try {
    if (signal.aborted) return
    await Promise.all(Array.from({ length: Math.min(groups.size, COVER_CONCURRENCY) }, paintNext))
  } finally {
    clearTimeout(timer)
    signal.removeEventListener('abort', stop)
  }
}

export async function downloadTierListPng(board, root, signal) {
  const canvas = document.createElement('canvas')
  const context = canvas.getContext('2d')
  if (!context) throw new Error('Canvas is unavailable.')
  const layout = layoutBoard(context, board, root)
  const scale = Math.min(1, MAX_HEIGHT / layout.height)
  canvas.width = Math.floor(WIDTH * scale)
  canvas.height = Math.min(MAX_HEIGHT, Math.ceil(layout.height * scale))
  context.scale(scale, scale)
  paintBoard(context, layout)
  await paintAvailableCovers(context, layout, signal)
  if (signal.aborted) return
  const png = await new Promise(resolve => canvas.toBlob(resolve, 'image/png'))
  if (signal.aborted) return
  if (!png) throw new Error('PNG encoding failed.')

  const name = Array.from(layout.title.normalize('NFC').replace(/[^\p{L}\p{N}\p{M}._-]+/gu, '-'))
    .slice(0, 90).join('').replace(/^[._-]+|[._-]+$/g, '')
  const objectUrl = URL.createObjectURL(png)
  const link = document.createElement('a')
  try {
    link.href = objectUrl
    link.download = name ? `tier-list-${name}.png` : 'tier-list.png'
    document.body.append(link)
    link.click()
  } finally {
    link.remove()
    setTimeout(() => URL.revokeObjectURL(objectUrl), 1000)
  }
}
