import assert from 'node:assert/strict'
import { test } from 'node:test'
import { deflateSync, crc32 } from 'node:zlib'
import { coverCrop, inspectCoverSource, MAX_ORIGINAL_BYTES } from '../src/services/customTierListCover.js'
import { tierListRepository } from '../src/services/tierListRepository.js'

function chunk(type, bytes = Buffer.alloc(0)) {
  const size = Buffer.alloc(4)
  size.writeUInt32BE(bytes.length)
  const data = Buffer.concat([Buffer.from(type), bytes])
  const check = Buffer.alloc(4)
  check.writeUInt32BE(crc32(data))
  return Buffer.concat([size, data, check])
}

function png(width = 2, height = 1, chunks = []) {
  const header = Buffer.alloc(13)
  header.writeUInt32BE(width)
  header.writeUInt32BE(height, 4)
  header[8] = 8
  header[9] = 2
  return Buffer.concat([Buffer.from('89504e470d0a1a0a', 'hex'), chunk('IHDR', header), ...chunks,
    chunk('IDAT', deflateSync(Buffer.alloc(7))), chunk('IEND')])
}

const inspect = buffer => inspectCoverSource(Uint8Array.from(buffer).buffer)

test('cover source identification rejects active, animated, malformed and oversized inputs before decode', () => {
  const source = png()
  assert.deepEqual(inspect(source), { type: 'image/png', width: 2, height: 1 })
  assert.throws(() => inspect(png(8192, 8192)), /too large to decode/)
  assert.throws(() => inspect(png(8193, 1)), /too large to decode/)
  assert.throws(() => inspect(png(2, 1, [chunk('acTL', Buffer.alloc(8))])), /Animated PNG/)
  assert.throws(() => inspect(Buffer.from('524946461600000057454250565038580a00000002000000000000000000', 'hex')), /Animated PNG/)
  assert.throws(() => inspect(Buffer.concat([source, Buffer.from('trailing')])), /valid static/)
  assert.throws(() => inspect(Buffer.concat([source.subarray(0, -1), Buffer.from([0])])), /valid static/)
  for (const unsupported of [Buffer.from('GIF89asynthetic'), Buffer.from('<svg></svg>!'), Buffer.alloc(MAX_ORIGINAL_BYTES + 1)]) {
    assert.throws(() => inspect(unsupported), /valid static/)
  }
})

test('16:9 crop positions stay inside the source at both zoom limits', () => {
  const tall = { width: 1200, height: 1600 }
  const first = coverCrop(tall, { zoom: 100, horizontal: 0, vertical: 0 })
  const last = coverCrop(tall, { zoom: 300, horizontal: 100, vertical: 100 })
  assert.deepEqual(first, { width: 1200, height: 675, rangeX: 0, rangeY: 925, x: 0, y: 0 })
  assert.equal(last.x + last.width, 1200)
  assert.equal(last.y + last.height, 1600)
  assert.equal(last.width / last.height, 16 / 9)
})

test('custom cover writes bind account, saved revision and processed PNG to the guarded request', async () => {
  const coverId = 'c'.repeat(32)
  const processed = new Blob([png()], { type: 'image/png' })
  const current = () => true
  const { signal } = new AbortController()
  const calls = []
  const api = tierListRepository(async (url, options) => {
    calls.push({ url, options })
    return options.method === 'PUT' ? { coverId, coverMode: 'custom', revision: 3 }
      : { coverId: null, coverMode: 'automatic', revision: 4 }
  })
  assert.deepEqual(await api.updateCustomCover('12', 2, '42', processed, current, signal),
    { revision: 3, coverId, coverMode: 'custom', coverSources: [] })
  assert.deepEqual(calls[0], { url: '/api/v1/tier-lists/12/custom-cover', options: {
    timeoutMs: 12000, method: 'PUT', rawBody: processed, isCurrent: current, signal,
    headers: { 'X-Account-ID': '42', 'X-Tier-List-Revision': '2', 'Content-Type': 'image/png' },
  } })
  assert.equal((await api.updateCustomCover('12', 3, '42', null, current, signal)).coverId, null)
  assert.equal(calls[1].options.method, 'DELETE')
  assert.equal(Object.hasOwn(calls[1].options, 'rawBody'), false)
  const stale = tierListRepository(async () => ({ coverId, coverMode: 'custom', revision: 2 }))
  await assert.rejects(stale.updateCustomCover('12', 2, '42', processed, current, signal), { code: 'invalid_response' })
})
