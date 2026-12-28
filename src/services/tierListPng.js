import { lanes, UNRANKED } from '../../prototypes/tier-lists/board.js'
import { CUSTOM_MEDIA_SOURCE, CUSTOM_MEDIA_TYPES } from '../domain/tierListCustomMedia.js'
import { usesIgdbHost } from '../domain/igdb.js'
import { TIER_LIST_COVER } from '../domain/tierLists.js'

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

// Verwijder IGDB-gegevens vóór tekstmeting, initialen en het laden van afbeeldingen.
function exportItem(item) {
  if (item.source === 'igdb') return { mediaType: 'game', title: 'Game', artworkImage: null }
  if (item.artworkImage && usesIgdbHost(item.artworkImage)) {
    return { ...item, artworkImage: null }
  }
  return item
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
      const row = lane.items.slice(index, index + COLUMNS).map(exportItem).map((item, column) => {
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

function paintCover(context, card, colors, image, width = COVER_WIDTH, height = COVER_HEIGHT) {
  context.save()
  try {
    roundBox(context, card.x, card.y, width, height, card.radius ?? 9)
    context.clip()
    context.fillStyle = colors.artwork
    context.fillRect(card.x, card.y, width, height)
    if (image?.naturalWidth && image.naturalHeight) {
      const scale = Math.min(width / image.naturalWidth, height / image.naturalHeight)
      const imageWidth = image.naturalWidth * scale
      const imageHeight = image.naturalHeight * scale
      context.drawImage(image, card.x + (width - imageWidth) / 2, card.y + (height - imageHeight) / 2, imageWidth, imageHeight)
    } else {
      context.font = '500 14px system-ui, sans-serif'
      context.textAlign = 'center'
      context.fillStyle = colors.muted
      context.fillText(card.placeholder ?? 'No cover', card.x + width / 2, card.y + height / 2 - 7)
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

async function paintAvailableCovers(layout, signal, paint) {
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
        try { paint(card, image) }
        catch { paint(card) }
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
  await paintAvailableCovers(layout, signal, (card, image) => paintCover(context, card, layout.colors, image))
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

const THUMBNAIL = {
  margin: 24, rail: 164, gap: 7, maxLanes: 6, maxCards: 10,
  colors: { background: '#191d24', surface: '#272d37', artwork: '#353e4b', text: '#1e252e', muted: '#c4ccd8' },
  accents: { Lime: '#bed77a', Amber: '#e9b161', Coral: '#f19a91', Teal: '#81c9b9', Violet: '#b8aceb', Slate: '#a0b2bd' },
}
function thumbnailArtwork(item) {
  if (item.source === 'tmdb') {
    return item.artworkImage?.replace(/^(https:\/\/image\.tmdb\.org\/t\/p\/)w[0-9]+\//, '$1w185/')
  }
  return item.artworkImage
}

function thumbnailRanks(board) {
  const { maxLanes } = THUMBNAIL
  const ranked = board.tiers
  if (ranked.length >= maxLanes) {
    const selected = new Set()
    for (const tier of [...ranked.filter(tier => tier.items.length), ...ranked]) {
      if (selected.size === maxLanes) break
      selected.add(tier)
    }
    return ranked.filter(tier => selected.has(tier))
  }
  return board.unranked.length ? lanes(board) : ranked
}

function simplifyArtwork(context, cards, width, height) {
  const tile = document.createElement('canvas')
  tile.width = Math.ceil(width / 2)
  tile.height = Math.ceil(height / 2)
  const sample = tile.getContext('2d', { alpha: false })
  if (!sample) return

  // Verlaag alleen het detail van de al getekende afbeeldingen. De labels en bordkleuren blijven scherp.
  for (const { x, y, radius } of cards) {
    sample.drawImage(context.canvas, x, y, width, height, 0, 0, tile.width, tile.height)
    context.save()
    roundBox(context, x, y, width, height, radius)
    context.clip()
    context.imageSmoothingEnabled = false
    context.drawImage(tile, x, y, width, height)
    context.restore()
  }
}

export async function renderTierListCover(board, signal) {
  const { width, height, maxBytes } = TIER_LIST_COVER
  const { margin, rail, gap, maxCards, colors, accents } = THUMBNAIL
  const canvas = document.createElement('canvas')
  canvas.width = width
  canvas.height = height
  const context = canvas.getContext('2d', { alpha: false })
  if (!context) throw new Error('Canvas is unavailable.')

  const selected = thumbnailRanks(board)
  const omittedTiers = board.tiers.length - selected.filter(tier => tier.id !== UNRANKED).length
  const omittedUnranked = selected.some(tier => tier.id === UNRANKED) ? 0 : board.unranked.length
  const footer = [omittedTiers ? `+${omittedTiers} more ${omittedTiers === 1 ? 'tier' : 'tiers'}` : '',
    omittedUnranked ? `${omittedUnranked} unranked` : ''].filter(Boolean).join(' · ')
  const footerHeight = footer ? 30 : 0
  const available = height - 2 * margin - footerHeight
  const rowHeight = Math.min(114, Math.floor((available - (selected.length - 1) * gap) / selected.length))
  const rankHeight = selected.length * (rowHeight + gap) - gap
  let y = margin + Math.floor((available - rankHeight) / 2)
  const cardHeight = Math.min(94, rowHeight - 14)
  const cardWidth = Math.min(54, Math.round(cardHeight * 0.72))
  const artworkCards = []
  const paint = (card, image) => {
    paintCover(context, card, colors, image, cardWidth, cardHeight)
    if (image?.naturalWidth && image.naturalHeight) artworkCards.push(card)
  }

  context.textBaseline = 'top'
  context.fillStyle = colors.background
  context.fillRect(0, 0, width, height)
  const ranks = selected.map(tier => {
    roundBox(context, margin, y, width - 2 * margin, rowHeight, 8)
    context.fillStyle = colors.surface
    context.fill()
    roundBox(context, margin, y, rail, rowHeight, 8)
    context.fillStyle = accents[tier.color] ?? accents.Slate
    context.fill()

    const font = '700 22px system-ui, sans-serif'
    context.font = font
    const lines = wrapText(context, tier.name, rail - 26)
    if (lines.length > 2) {
      lines.length = 2
      while (context.measureText(lines[1] + '…').width > rail - 26) lines[1] = Array.from(lines[1]).slice(0, -1).join('')
      lines[1] += '…'
    }
    paintText(context, { font, lines, lineHeight: 25 }, margin + 13, y + Math.floor((rowHeight - lines.length * 25) / 2), colors.text)

    const cards = tier.items.slice(0, maxCards).map(exportItem).map((item, index) => ({
      x: margin + rail + 12 + index * (cardWidth + gap),
      y: y + Math.floor((rowHeight - cardHeight) / 2),
      radius: 5, artworkImage: thumbnailArtwork(item), placeholder: Array.from(item.title.trim()).slice(0, 2).join('').toUpperCase(),
    }))
    for (const card of cards) paint(card)
    if (tier.items.length > cards.length) {
      context.font = '600 19px system-ui, sans-serif'
      context.fillStyle = colors.muted
      context.fillText(`+${tier.items.length - cards.length}`, cards.at(-1).x + cardWidth + 15, y + Math.floor((rowHeight - 23) / 2))
    }
    y += rowHeight + gap
    return { cards }
  })
  if (footer) {
    context.fillStyle = colors.muted
    context.font = '600 18px system-ui, sans-serif'
    context.fillText(footer, margin + 2, height - margin - 20)
  }

  await paintAvailableCovers({ ranks }, signal, paint)
  if (signal.aborted) return null
  const encode = () => new Promise(resolve => canvas.toBlob(resolve, 'image/png'))
  let png = await encode()
  if (signal.aborted) return null
  if (png?.size > maxBytes && artworkCards.length) {
    simplifyArtwork(context, artworkCards, cardWidth, cardHeight)
    png = await encode()
    if (signal.aborted) return null
  }
  if (!png || png.size > maxBytes) throw new Error('Could not encode a cover within the size limit.')
  return png
}
