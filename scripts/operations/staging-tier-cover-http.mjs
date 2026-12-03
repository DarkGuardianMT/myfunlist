import { deflateSync } from 'node:zlib'
import { pathToFileURL } from 'node:url'

export const origin = 'https://lightcyan-snake-955164.hostingersite.com'
const github = 'https://api.github.com/repos/DarkGuardianMT/myfunlist'
const baseline = '131ee6bfe993a85e138b8abaf11c5472425f52f8'
const reviewed = 'ec0109f52c3bb42c93da62f1d748fefb8b41d684'

export function check(valid, message) {
  if (!valid) throw new Error(message)
}

export function request(url, options = {}) {
  return fetch(url, { redirect: 'error', signal: AbortSignal.timeout(15000), ...options })
}

function chunk(type, data) {
  const contents = Buffer.concat([Buffer.from(type), data])
  let crc = 0xffffffff
  for (const byte of contents) {
    crc ^= byte
    for (let bit = 0; bit < 8; bit++) crc = (crc >>> 1) ^ (crc & 1 ? 0xedb88320 : 0)
  }
  const length = Buffer.alloc(4)
  length.writeUInt32BE(data.length)
  const checksum = Buffer.alloc(4)
  checksum.writeUInt32BE(~crc >>> 0)
  return Buffer.concat([length, contents, checksum])
}

export function fixturePng(color, full = false) {
  const signature = Buffer.from('89504e470d0a1a0a', 'hex')
  const header = Buffer.alloc(13)
  header.writeUInt32BE(960, 0)
  header.writeUInt32BE(540, 4)
  header[8] = 8
  header[9] = 2
  const row = Buffer.alloc(960 * 3 + 1, color)
  row[0] = 0
  const chunks = [signature, chunk('IHDR', header),
    chunk('IDAT', deflateSync(Buffer.concat(Array(540).fill(row)))), chunk('IEND', Buffer.alloc(0))]
  if (full) {
    const text = Buffer.alloc(1048576 - Buffer.concat(chunks).length - 12, 120)
    text.write('fixture\0')
    chunks.splice(2, 0, chunk('tEXt', text))
  }
  return Buffer.concat(chunks)
}

function checkCsp(response, html) {
  const policies = (response.headers.get('content-security-policy') ?? '').split(',').filter(Boolean)
  for (const [tag] of html.matchAll(/<meta\b[^>]*>/gi)) {
    if (!/http-equiv\s*=\s*(?:"content-security-policy"|'content-security-policy'|content-security-policy\b)/i.test(tag)) continue
    const match = /\bcontent\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+))/i.exec(tag)
    check(match, 'Unrecognized enforcing CSP meta tag.')
    policies.push(match[1] ?? match[2] ?? match[3])
  }
  for (const policy of policies) {
    const directives = policy.trim().split(';').map(directive => directive.trim().split(/\s+/))
    const images = directives.find(([name]) => name.toLowerCase() === 'img-src')
      ?? directives.find(([name]) => name.toLowerCase() === 'default-src')
    check(!images || images.slice(1).some(value => value.toLowerCase() === 'blob:'), 'Staging CSP blocks blob images.')
  }
}

async function preflight() {
  const token = process.env.GH_TOKEN
  check(token, 'Missing GitHub workflow authorization.')
  const readGitHub = async path => {
    const response = await request(github + path, { headers: { Authorization: 'Bearer ' + token } })
    check(response.ok, 'GitHub could not verify the release refs.')
    return response.json()
  }
  const [pr, main] = await Promise.all([readGitHub('/pulls/28'), readGitHub('/git/ref/heads/main')])
  check(pr.state === 'open' && !pr.draft && pr.head.sha === reviewed && pr.head.ref === 'review/tier-list-auto-covers'
    && pr.head.repo.full_name === 'DarkGuardianMT/myfunlist' && pr.base.ref === 'main'
    && pr.base.sha === baseline && main.object.sha === baseline, 'Reviewed head or main baseline changed.')
  for (const path of ['/', '/community', '/u/cover_release_probe']) {
    const response = await request(origin + path)
    check(response.ok && /text\/html/i.test(response.headers.get('content-type') ?? ''), 'Staging SPA did not serve HTML.')
    checkCsp(response, await response.text())
  }
  const png = fixturePng(40, true)
  check(png.length === 1048576, 'The raw transport fixture has the wrong size.')
  const response = await request(origin + '/api/v1/tier-lists/1',
    { method: 'PUT', headers: { 'Content-Type': 'image/png' }, body: png })
  check(response.status === 401 && (await response.json()).error?.code === 'unauthenticated',
    'Raw 1 MiB PNG transport did not reach the protected staging PHP route.')
  console.log('Approved GitHub refs, blob-capable CSP and raw 1 MiB HTTPS PUT transport to PHP verified.')
}

async function paused() {
  const routes = [['PATCH', '/api/v1/profile'], ['PUT', '/api/v1/tier-lists/1'], ['DELETE', '/api/v1/lists/1']]
  let statuses
  for (let attempt = 0; attempt < 6; attempt++) {
    statuses = await Promise.all(routes.map(async ([method, path]) => {
      const response = await request(origin + path, { method })
      await response.body?.cancel()
      return response.status
    }))
    if (statuses.every(status => status === 503)) break
    await new Promise(resolve => setTimeout(resolve, 3000))
  }
  check(statuses.every(status => status === 503), 'Staging write pause returned unexpected HTTP statuses ' + statuses.join(', ') + '.')
  const response = await request(origin + '/api/v1/health')
  check(response.ok && (await response.json()).data?.status === 'ok', 'Staging health failed during the write pause.')
  console.log('HTTPS verified the temporary write pause and healthy reads.')
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  try {
    const mode = process.argv[2]
    if (mode === 'preflight') await preflight()
    else if (mode === 'paused') await paused()
    else throw new Error('Invalid release operation.')
  } catch (error) {
    console.error(error.message)
    process.exitCode = 1
  }
}
