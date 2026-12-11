// Image inventory + SEO audit (Image SEO brief, priority P0: "Inventory existing images").
//
// Reads the BUILT, prerendered pages (frontend/dist/<route>/index.html - run `npm run build:seo`
// first), finds every <img> on every public page plus each page's social-sharing image, then
// measures each file on disk. Writes:
//
//   docs/image-seo/image-inventory.csv   one row per (page, image): URL, filename, alt text,
//                                        declared + real dimensions, file size, format, flags
//   docs/image-seo/IMAGE-AUDIT.md        the readable summary (counts, worst offenders, to-do)
//   api/image_pages.json                 page -> images map that image-sitemap.php reads
//
//   cd frontend && npm run images:audit            (or: node ../scripts/image-audit.mjs)
//
// It only READS the site and writes reports: it never renames, moves or deletes an image.

import { readFile, writeFile, mkdir, readdir, stat } from 'node:fs/promises'
import { existsSync } from 'node:fs'
import { join, dirname, extname, basename } from 'node:path'
import { fileURLToPath } from 'node:url'

const __dirname = dirname(fileURLToPath(import.meta.url))
const ROOT = join(__dirname, '..')
const DIST = join(ROOT, 'frontend', 'dist')
const PUBLIC = join(ROOT, 'frontend', 'public')
const OUT_DIR = join(ROOT, 'docs', 'image-seo')
const ORIGIN = 'https://frantzcoutard.com'

if (!existsSync(join(DIST, 'index.html'))) {
  console.error('frontend/dist not found - run "npm run build:seo" in frontend/ first.')
  process.exit(1)
}

/* ---------- find prerendered pages ---------- */
async function walk(dir, out = []) {
  for (const e of await readdir(dir, { withFileTypes: true })) {
    const p = join(dir, e.name)
    if (e.isDirectory()) { if (e.name !== 'assets' && e.name !== 'academy' && e.name !== 'docs') await walk(p, out) }
    else if (e.name === 'index.html') out.push(p)
  }
  return out
}
const pageFiles = await walk(DIST)
const pages = pageFiles.map((f) => {
  const rel = f.slice(DIST.length).replace(/\\/g, '/').replace(/\/index\.html$/, '')
  return { route: rel === '' ? '/' : rel, file: f }
}).sort((a, b) => a.route.localeCompare(b.route))

/* ---------- parse <img> tags ---------- */
const decode = (s) => s.replace(/&amp;/g, '&').replace(/&quot;/g, '"').replace(/&#x27;|&#39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>')
function attrs(tag) {
  const out = {}
  for (const m of tag.matchAll(/([a-zA-Z:-]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+)))?/g)) {
    if (m[1] === 'img') continue
    out[m[1].toLowerCase()] = m[2] ?? m[3] ?? m[4] ?? ''
  }
  return out
}
function normalise(src) {
  if (!src || src.startsWith('data:')) return null
  let s = decode(src.trim())
  if (/^https?:\/\//i.test(s)) {
    try { const u = new URL(s); if (!/^(www\.)?frantzcoutard\.com$/i.test(u.hostname)) return { external: s }; s = u.pathname } catch { return null }
  }
  return { path: s.split('?')[0].split('#')[0] }
}
function localFile(path) {
  if (path.startsWith('/api/uploads/')) return join(ROOT, path)
  for (const base of [DIST, PUBLIC]) { const f = join(base, path); if (existsSync(f)) return f }
  return null
}

/* ---------- read real pixel size from the file header (no image library needed) ---------- */
async function dimensions(file) {
  try {
    const b = await readFile(file)
    const ext = extname(file).toLowerCase()
    if (ext === '.png' && b.length > 24) return { w: b.readUInt32BE(16), h: b.readUInt32BE(20) }
    if (ext === '.gif' && b.length > 10) return { w: b.readUInt16LE(6), h: b.readUInt16LE(8) }
    if (ext === '.jpg' || ext === '.jpeg') {
      let i = 2
      while (i + 9 < b.length) {
        if (b[i] !== 0xff) { i++; continue }
        const m = b[i + 1]
        if (m >= 0xc0 && m <= 0xcf && ![0xc4, 0xc8, 0xcc].includes(m)) return { h: b.readUInt16BE(i + 5), w: b.readUInt16BE(i + 7) }
        i += 2 + b.readUInt16BE(i + 2)
      }
    }
    if (ext === '.webp' && b.length > 30 && b.toString('ascii', 0, 4) === 'RIFF') {
      const fmt = b.toString('ascii', 12, 16)
      if (fmt === 'VP8 ') return { w: b.readUInt16LE(26) & 0x3fff, h: b.readUInt16LE(28) & 0x3fff }
      if (fmt === 'VP8L') { const v = b.readUInt32LE(21); return { w: (v & 0x3fff) + 1, h: ((v >> 14) & 0x3fff) + 1 } }
      if (fmt === 'VP8X') return { w: 1 + (b[24] | (b[25] << 8) | (b[26] << 16)), h: 1 + (b[27] | (b[28] << 8) | (b[29] << 16)) }
    }
  } catch { /* unreadable */ }
  return {}
}

/* ---------- same naming rule as images_is_generic_name() in api/images.php ---------- */
const FILLER = new Set(['img', 'image', 'images', 'imag', 'dsc', 'dscn', 'dscf', 'pxl', 'pic', 'pics', 'pict', 'photo', 'photos', 'picture', 'pictures',
  'screenshot', 'screen', 'shot', 'capture', 'scan', 'untitled', 'unnamed', 'download', 'file', 'upload', 'uploads', 'media', 'whatsapp', 'wa', 'logo',
  'cover', 'banner', 'header', 'hero', 'thumb', 'thumbnail', 'final', 'copy', 'new', 'old', 'test', 'tmp', 'temp', 'gallery', 'award', 'v', 'edit',
  'edited', 'of', 'the', 'a', 'and', 'frantz', 'coutard', 'fc', 'trendcatch'])
function slugOf(file) {
  return file.replace(/\.[^.]+$/, '').normalize('NFKD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '')
}
function isGenericName(slug) {
  if (!slug) return true
  if (/^[0-9a-f-]{12,}$/.test(slug)) return true
  if (/^(media|image|img|photo|pic)-[0-9a-f]{8,}/.test(slug)) return true
  for (let tok of slug.split('-')) {
    tok = tok.replace(/\d+/g, '')
    if (!tok || FILLER.has(tok) || /^[0-9a-f]{8,}$/.test(tok)) continue
    return false
  }
  return true
}

/* ---------- collect ---------- */
const rows = []              // one per (page, image)
const pageImages = {}        // route -> Set(path) for the sitemap
const sizeCache = new Map()
const meta = async (path) => {
  if (sizeCache.has(path)) return sizeCache.get(path)
  const f = localFile(path)
  let r = { exists: false }
  if (f) { const s = await stat(f); r = { exists: true, bytes: s.size, ...(await dimensions(f)) } }
  sizeCache.set(path, r)
  return r
}

for (const pg of pages) {
  const html = await readFile(pg.file, 'utf8')
  // The rendered body only (drop <head> scripts/JSON-LD so a URL inside structured data is not read as an <img>).
  const body = html.slice(html.indexOf('<body'))
  const found = []
  // <picture> with a WebP <source>: browsers load the WebP, the <img> src stays the old address.
  const viaWebp = new Set()
  for (const p of body.matchAll(/<picture\b[\s\S]*?<\/picture>/gi)) {
    if (/<source\b[^>]*type="image\/webp"/i.test(p[0])) { const i = p[0].match(/<img\b[^>]*>/i); if (i) viaWebp.add(attrs(i[0]).src) }
  }
  for (const m of body.matchAll(/<img\b[^>]*>/gi)) {
    const a = attrs(m[0])
    found.push({ kind: 'img', webp: viaWebp.has(a.src), src: a.src, alt: a.alt, hasAlt: 'alt' in a, width: a.width, height: a.height, loading: a.loading, srcset: a.srcset })
  }
  const og = html.match(/<meta\s+property="og:image"\s+content="([^"]*)"/i)
  if (og) found.push({ kind: 'social', src: og[1], hasAlt: true, alt: (html.match(/<meta\s+property="og:image:alt"\s+content="([^"]*)"/i) || [])[1] || '' })

  const seen = new Set()
  for (const f of found) {
    const n = normalise(f.src)
    if (!n) continue
    const key = f.kind + '|' + (n.path || n.external)
    if (seen.has(key)) continue
    seen.add(key)
    const file = n.path ? basename(n.path) : basename(new URL(n.external).pathname)
    const flags = []
    let info = { exists: false }
    if (n.path) {
      info = await meta(n.path)
      if (!info.exists) flags.push('FILE-NOT-FOUND')
      else {
        const ext = extname(file).toLowerCase()
        if (f.webp) flags.push('WEBP-VIA-PICTURE(ok)')
        else {
          if (info.bytes > 800 * 1024) flags.push('HUGE-FILE(>800KB)')
          else if (info.bytes > 300 * 1024) flags.push('LARGE-FILE(>300KB)')
          if (['.png', '.jpg', '.jpeg', '.gif'].includes(ext)) flags.push('NOT-WEBP')
        }
      }
      if (f.kind === 'img') {
        if (info.w && info.w > 2400) flags.push('OVER-2400PX')
        const gen = isGenericName(slugOf(file))
        if (gen) flags.push('GENERIC-FILENAME')
        pageImages[pg.route] ??= new Set()
        if (!/favicon|apple-touch-icon/i.test(n.path)) pageImages[pg.route].add(n.path)
      }
    } else flags.push('EXTERNAL-HOST')
    if (f.kind === 'img') {
      if (!f.hasAlt) flags.push('MISSING-ALT')
      else if (f.alt.trim() === '') flags.push('EMPTY-ALT(decorative?)')
      else if (/\.(jpe?g|png|webp|gif|svg)$/i.test(f.alt) || /^(image|photo|picture|img|logo|banner)\s*\d*$/i.test(f.alt.trim())) flags.push('WEAK-ALT')
      if (!f.width || !f.height) flags.push('NO-WIDTH-HEIGHT')
      if (f.loading !== 'lazy' && f.loading !== 'eager') flags.push('NO-LOADING-ATTR')
    }
    rows.push({
      page: pg.route, kind: f.kind, url: n.path ? ORIGIN + n.path : n.external, filename: file, alt: f.alt ?? '',
      width_attr: f.width || '', height_attr: f.height || '', loading: f.loading || '', srcset: f.srcset ? 'yes' : '',
      real_w: info.w || '', real_h: info.h || '', bytes: info.bytes ?? '', format: extname(file).slice(1).toLowerCase(), flags: flags.join(' '),
    })
  }
}

/* ---------- write outputs ---------- */
await mkdir(OUT_DIR, { recursive: true })
const cols = ['page', 'kind', 'url', 'filename', 'alt', 'width_attr', 'height_attr', 'loading', 'srcset', 'real_w', 'real_h', 'bytes', 'format', 'flags']
const csv = [cols.join(',')].concat(rows.map((r) => cols.map((c) => `"${String(r[c] ?? '').replace(/"/g, '""')}"`).join(','))).join('\n')
await writeFile(join(OUT_DIR, 'image-inventory.csv'), '﻿' + csv, 'utf8')

/* The image sitemap lists only pages sitemap.php lists unconditionally (indexable, always real). Left out on purpose:
   - /blog/N and /careers/N: image-sitemap.php reads those from the database on every request, and this build
     may have been made against a different database;
   - /store, /donate, /winners, /careers, founding-sponsors: held out of sitemap.php until they have real content;
   - images that sit on most pages (the header/footer logo) except under "/" - they are site chrome, not page content. */
const INDEXABLE = new Set(['/', '/about', '/projects', '/awards', '/references', '/events', '/blog', '/resources', '/partner', '/media', '/contact',
  '/new-school', '/rules', '/new-school/become-a-founding-sponsor', '/terms', '/privacy'])
const pageCount = Object.keys(pageImages).length || 1
const useCount = {}
for (const set of Object.values(pageImages)) for (const p of set) useCount[p] = (useCount[p] || 0) + 1
const manifest = { generated: new Date().toISOString().slice(0, 10), note: 'Written by scripts/image-audit.mjs; read by image-sitemap.php.', pages: {} }
for (const [route, set] of Object.entries(pageImages)) {
  if (!INDEXABLE.has(route)) continue
  manifest.pages[route] = [...set].filter((p) => route === '/' || useCount[p] / pageCount < 0.6).sort()
}
await writeFile(join(ROOT, 'api', 'image_pages.json'), JSON.stringify(manifest, null, 2) + '\n', 'utf8')

const imgRows = rows.filter((r) => r.kind === 'img')
const uniqueFiles = new Map()
for (const r of imgRows) { if (!uniqueFiles.has(r.url)) uniqueFiles.set(r.url, { ...r, pages: [] }); uniqueFiles.get(r.url).pages.push(r.page) }
const count = (flag) => imgRows.filter((r) => r.flags.includes(flag)).length
const uniq = (flag) => [...uniqueFiles.values()].filter((r) => r.flags.includes(flag))
const kb = (n) => (n ? Math.round(n / 1024) + ' KB' : '')
const list = (arr, fmt) => arr.length ? arr.map(fmt).join('\n') : '_None._'
const totalBytes = [...uniqueFiles.values()].reduce((s, r) => s + (Number(r.bytes) || 0), 0)

const md = `# Image SEO audit

Generated ${manifest.generated} by \`scripts/image-audit.mjs\` from the built, prerendered pages. Full data: \`image-inventory.csv\`.

| | |
|---|---|
| Pages scanned | ${pages.length} |
| Image placements (page x image) | ${imgRows.length} |
| Unique image files | ${uniqueFiles.size} |
| Total size of those files | ${(totalBytes / 1048576).toFixed(1)} MB |
| Placements with **no alt attribute** | ${count('MISSING-ALT')} |
| Placements with empty alt (fine only if purely decorative) | ${count('EMPTY-ALT')} |
| Placements with weak alt text | ${count('WEAK-ALT')} |
| Placements with no width/height (layout shift) | ${count('NO-WIDTH-HEIGHT')} |
| Unique files with a generic file name | ${uniq('GENERIC-FILENAME').length} |
| Unique files over 300 KB | ${uniq('LARGE-FILE').length + uniq('HUGE-FILE').length} |
| Unique files still PNG/JPG/GIF (not WebP) | ${uniq('NOT-WEBP').length} |
| Files referenced but not found on disk | ${uniq('FILE-NOT-FOUND').length} |

## Missing alt attribute
${list(imgRows.filter((r) => r.flags.includes('MISSING-ALT')), (r) => `- \`${r.page}\` - ${r.filename}`)}

## Empty alt (confirm each is decorative)
${list(imgRows.filter((r) => r.flags.includes('EMPTY-ALT')), (r) => `- \`${r.page}\` - ${r.filename}`)}

## Weak alt text
${list(imgRows.filter((r) => r.flags.includes('WEAK-ALT')), (r) => `- \`${r.page}\` - ${r.filename} - alt="${r.alt}"`)}

## Generic file names (candidates for the naming standard)
These are **not** renamed automatically: a live file must keep its address (or get a permanent 301) and must be looked at before it is named.
${list(uniq('GENERIC-FILENAME'), (r) => `- ${r.filename} - ${kb(r.bytes)} - used on ${[...new Set(r.pages)].join(', ')}`)}

## Heaviest files
${list([...uniqueFiles.values()].filter((r) => r.bytes).sort((a, b) => b.bytes - a.bytes).slice(0, 15), (r) => `- ${r.filename} - ${kb(r.bytes)}${r.real_w ? ` (${r.real_w}x${r.real_h})` : ''} - ${r.flags.replace(/\s+/g, ' ')}`)}

## Missing files
${list(uniq('FILE-NOT-FOUND'), (r) => `- ${r.url} (on ${[...new Set(r.pages)].join(', ')})`)}
`
await writeFile(join(OUT_DIR, 'IMAGE-AUDIT.md'), md, 'utf8')

console.log(`pages: ${pages.length}  placements: ${imgRows.length}  unique files: ${uniqueFiles.size}`)
for (const f of ['MISSING-ALT', 'EMPTY-ALT', 'WEAK-ALT', 'NO-WIDTH-HEIGHT']) console.log(`${f}: ${count(f)}`)
for (const f of ['GENERIC-FILENAME', 'LARGE-FILE', 'HUGE-FILE', 'NOT-WEBP', 'FILE-NOT-FOUND']) console.log(`${f}: ${uniq(f).length} unique files`)
