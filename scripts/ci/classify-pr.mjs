import { execFileSync } from 'node:child_process'
import { appendFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { pathToFileURL } from 'node:url'

export function classifyChanges(paths) {
  const checks = { frontend: false, backend: false, database: false }
  for (const path of paths) {
    if (/^(?:docs\/.*|[^/]+)\.md$/.test(path)) continue
    if (/^(?:src|public|tests|prototypes)\//.test(path)
      || /^(?:index\.html|package(?:-lock)?\.json|(?:vite(?:\.ui)?|playwright)\.config\.js)$/.test(path)) {
      checks.frontend = true
    } else if (/^backend\/src\/(?:Provider\/(?!OpenLibrary)[^/]+|Http\/Controllers\/(?:Discover|Media)Controller)\.php$/.test(path)) {
      checks.backend = true
    } else if (path.startsWith('backend/')) {
      checks.backend = true
      checks.database = true
      if (/^backend\/(?:config\/|src\/(?:Auth\/|Http\/Middleware\/|Infrastructure\/Database\.php))/.test(path)) {
        checks.frontend = true
      }
    } else {
      return { frontend: true, backend: true, database: true }
    }
  }
  return checks
}

if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href) {
  const base = process.env.PR_BASE_SHA
  if (!/^[a-f0-9]{40}$/.test(base ?? '') || !process.env.GITHUB_OUTPUT) throw new Error('Missing PR base or CI output.')
  // De mergecheckout moet op de opgegeven basis rusten. Een onvolledige diff stopt de workflow.
  execFileSync('git', ['merge-base', '--is-ancestor', base, 'HEAD'], { stdio: 'inherit' })
  execFileSync('git', ['diff', '--check', base, 'HEAD', '--'], { stdio: 'inherit' })
  // Zonder hernoemingsdetectie telt een verplaatsing altijd mee op zowel het oude als het nieuwe pad.
  const paths = execFileSync('git', ['diff', '--name-only', '--no-renames', '-z', base, 'HEAD', '--'], {
    encoding: 'utf8',
    maxBuffer: 8 * 1024 * 1024,
  }).split('\0').filter(Boolean)
  const checks = classifyChanges(paths)
  appendFileSync(process.env.GITHUB_OUTPUT, Object.entries(checks).map(([key, value]) => `${key}=${value}\n`).join(''))
  console.log(`Checked diff whitespace. Planned verification: ${JSON.stringify(checks)}`)
}
