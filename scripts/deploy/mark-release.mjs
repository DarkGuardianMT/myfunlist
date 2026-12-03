import { readFileSync, writeFileSync } from 'node:fs'

const release = process.argv[2]
const index = 'dist/index.html'
if (!/^[a-f0-9]{40}$/.test(release ?? '')) throw new Error('Expected the full release commit.')
const html = readFileSync(index, 'utf8')
if (!html.includes('</head>') || html.includes('name="myfunlist-release"')) throw new Error('Unexpected built index.')
writeFileSync(index, html.replace('</head>', `<meta name="myfunlist-release" content="${release}">\n</head>`))
