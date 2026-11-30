// Live SEO check: run it against the deployed site and keep the output as the "after"
// evidence the SEO handoff PDFs ask the administrator to return.
//
//   node scripts/seo-verify.mjs                          # https://frantzcoutard.com
//   node scripts/seo-verify.mjs --base=http://127.0.0.1:8089   # a local/test stack
//   node scripts/seo-verify.mjs --staging=https://staging.example.com
//   node scripts/seo-verify.mjs --json                   # machine-readable output
//
// It reads RAW HTML - what a crawler gets before running any JavaScript - plus robots.txt,
// the sitemap, the www/http redirects and the first article image. It cannot replace the
// Search Console live URL test (that runs Google's own renderer), but it catches the
// things that test would flag: a challenge page, a blocked image, a missing H1, duplicate
// structured data, a staging URL in the sitemap. Exit code is 1 if anything FAILs.

const arg = (name) => {
  const hit = process.argv.find((a) => a === name || a.startsWith(name + '='))
  return hit ? (hit.includes('=') ? hit.slice(name.length + 1) : true) : null
}
const BASE = String(arg('--base') || 'https://frantzcoutard.com').replace(/\/+$/, '')
const STAGING = arg('--staging') ? String(arg('--staging')).replace(/\/+$/, '') : null
const AS_JSON = !!arg('--json')
const PRODUCTION = 'https://frantzcoutard.com'
const UA = 'Mozilla/5.0 (compatible; frantzcoutard-seo-verify/1.0)'

const results = []
const add = (level, area, msg) => results.push({ level, area, msg })
const pass = (area, msg) => add('PASS', area, msg)
const warn = (area, msg) => add('WARN', area, msg)
const fail = (area, msg) => add('FAIL', area, msg)

async function get(url, opts = {}) {
  try {
    const res = await fetch(url, { redirect: 'manual', headers: { 'User-Agent': UA, Accept: 'text/html,*/*' }, ...opts })
    return { res, status: res.status, headers: res.headers, text: opts.binary ? '' : await res.text() }
  } catch (e) {
    return { res: null, status: 0, headers: new Headers(), text: '', error: e.message }
  }
}

const decode = (s) => s.replace(/&amp;/g, '&').replace(/&#0?39;/g, "'").replace(/&quot;/g, '"').replace(/&lt;/g, '<').replace(/&gt;/g, '>')
const isChallenge = (html) => /One moment, please|Just a moment|Checking your browser|cf-browser-verification|captcha/i.test(html) && html.length < 20000

/* ---------- robots.txt (Google matching: longest rule wins, Allow wins a tie) ---------- */
function parseRobots(text) {
  const rules = []
  let inStar = false
  for (const raw of text.split(/\r?\n/)) {
    const line = raw.split('#')[0].trim()
    if (!line) continue
    const [k, ...rest] = line.split(':')
    const key = k.trim().toLowerCase()
    const val = rest.join(':').trim()
    if (key === 'user-agent') inStar = val === '*'
    else if (inStar && (key === 'allow' || key === 'disallow') && val) rules.push([key, val])
  }
  return rules
}
function robotsAllows(rules, path) {
  let best = [-1, 'allow']
  for (const [kind, pat] of rules) {
    const rx = new RegExp('^' + pat.replace(/[.+?^{}()|[\]\\]/g, '\\$&').replace(/\*/g, '.*').replace(/\$$/, '$$'))
    if (rx.test(path) && (pat.length > best[0] || (pat.length === best[0] && kind === 'allow'))) best = [pat.length, kind]
  }
  return best[1] === 'allow'
}

/* ---------- page inspection ---------- */
function inspect(html) {
  const visible = html.replace(/<noscript[\s\S]*?<\/noscript>/gi, '').replace(/<!--[\s\S]*?-->/g, '')
  const title = decode((html.match(/<title>([\s\S]*?)<\/title>/i) || [, ''])[1]).trim()
  const desc = decode((html.match(/<meta\s+name="description"\s+content="([^"]*)"/i) || [, ''])[1])
  const canonical = (html.match(/<link\s+rel="canonical"\s+href="([^"]+)"/i) || [, ''])[1]
  const robots = (html.match(/<meta\s+name="robots"\s+content="([^"]+)"/i) || [, ''])[1]
  const ogImage = (html.match(/<meta\s+property="og:image"\s+content="([^"]+)"/i) || [, ''])[1]
  const h1 = [...visible.matchAll(/<h1[\s>][\s\S]*?<\/h1>/gi)].length
  const ld = []
  for (const m of html.matchAll(/<script type="application\/ld\+json"[^>]*>([\s\S]*?)<\/script>/gi)) {
    try { ld.push(JSON.parse(m[1])) } catch { ld.push({ '@type': '(invalid JSON)' }) }
  }
  const types = ld.map((d) => d['@type'])
  const text = visible.replace(/<script[\s\S]*?<\/script>|<style[\s\S]*?<\/style>/gi, '').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim()
  return { title, desc, canonical, robots, ogImage, h1, ld, types, textLen: text.length }
}

async function main() {
  /* 1. robots.txt */
  const robotsRes = await get(BASE + '/robots.txt')
  let rules = []
  if (robotsRes.status !== 200) fail('robots.txt', `HTTP ${robotsRes.status}${robotsRes.error ? ' ' + robotsRes.error : ''}`)
  else if (isChallenge(robotsRes.text)) fail('robots.txt', 'served a verification/challenge page instead of the file')
  else if (!/^\s*(user-agent|sitemap|disallow|allow)\s*:/im.test(robotsRes.text)) fail('robots.txt', 'does not look like a robots.txt file')
  else {
    pass('robots.txt', `HTTP 200, ${robotsRes.headers.get('content-type') || 'no content-type'}`)
    rules = parseRobots(robotsRes.text)
    const expect = [
      ['/blog/9', true], ['/about', true], ['/api/uploads/media/media-0123456789abcdef.jpg', true],
      ['/api/uploads/media/applicant-cv.pdf', false], ['/api/uploads/new_school/work.mp4', false],
      ['/api/posts?page=1', true], ['/api/admin/posts', false], ['/api/auth/login', false], ['/admin', false],
    ]
    for (const [path, want] of expect) {
      const got = robotsAllows(rules, path)
      ;(got === want ? pass : fail)('robots.txt', `${path} is ${got ? 'allowed' : 'blocked'}${got === want ? '' : ' (expected ' + (want ? 'allowed' : 'blocked') + ')'}`)
    }
    if (!/sitemap:\s*https:\/\/frantzcoutard\.com\/sitemap\.xml/i.test(robotsRes.text)) warn('robots.txt', 'no Sitemap: line pointing at https://frantzcoutard.com/sitemap.xml')
  }

  /* 2. sitemap */
  const smRes = await get(BASE + '/sitemap.xml')
  let urls = []
  if (smRes.status !== 200) fail('sitemap', `HTTP ${smRes.status}`)
  else if (isChallenge(smRes.text)) fail('sitemap', 'served a verification/challenge page instead of XML')
  else if (!/<urlset/i.test(smRes.text)) fail('sitemap', 'not a <urlset> document')
  else {
    urls = [...smRes.text.matchAll(/<loc>([^<]+)<\/loc>/g)].map((m) => decode(m[1].trim()))
    pass('sitemap', `HTTP 200, ${urls.length} URLs, ${smRes.headers.get('content-type') || ''}`)
    const stray = urls.filter((u) => !u.startsWith(PRODUCTION + '/') && u !== PRODUCTION)
    if (BASE === PRODUCTION) (stray.length ? fail : pass)('sitemap', stray.length ? `non-production URLs listed: ${stray.slice(0, 3).join(', ')}` : 'every URL is on https://frantzcoutard.com')
    const dupes = urls.length - new Set(urls).size
    ;(dupes ? fail : pass)('sitemap', dupes ? `${dupes} duplicate URL(s)` : 'no duplicate URLs')
    for (const bad of ['/founding-sponsors', '/become-a-founding-sponsor']) {
      if (urls.some((u) => u.endsWith(bad) && !u.includes('/new-school/'))) fail('sitemap', `${bad} is listed but redirects to /new-school${bad}`)
    }
  }

  /* 3. www / http variants (only meaningful against the real domain) */
  if (BASE === PRODUCTION) {
    const www = await get('https://www.frantzcoutard.com/', { binary: true })
    const loc = www.headers.get('location') || ''
    ;([301, 308].includes(www.status) && loc.replace(/\/$/, '') === PRODUCTION ? pass : fail)('redirects', `https://www.frantzcoutard.com/ -> HTTP ${www.status} ${loc || '(no Location)'}`)
    const http = await get('http://frantzcoutard.com/', { binary: true })
    const hl = http.headers.get('location') || ''
    ;([301, 308].includes(http.status) && hl.replace(/\/$/, '') === PRODUCTION ? pass : fail)('redirects', `http://frantzcoutard.com/ -> HTTP ${http.status} ${hl || '(no Location)'}`)
  } else {
    warn('redirects', 'skipped (only checked against https://frantzcoutard.com)')
  }

  /* 4. pages */
  const core = ['/', '/about', '/blog', '/awards', '/projects', '/media', '/events', '/contact']
  const articlePaths = urls.map((u) => u.replace(PRODUCTION, '').replace(BASE, '')).filter((p) => /^\/blog\/\d+$/.test(p))
  const pages = [...new Set([...core, ...articlePaths])]
  let firstImage = null
  const titles = new Map()
  for (const p of pages) {
    const r = await get(BASE + p)
    const area = p
    if (r.status !== 200) { fail(area, `HTTP ${r.status}${r.error ? ' ' + r.error : ''}`); continue }
    if (isChallenge(r.text)) { fail(area, 'served a verification/challenge page (a crawler would not see the page)'); continue }
    const i = inspect(r.text)
    const issues = []
    const xrt = r.headers.get('x-robots-tag') || ''
    if (/noindex/i.test(xrt)) issues.push(`X-Robots-Tag: ${xrt}`)
    if (/noindex/i.test(i.robots)) issues.push(`meta robots: ${i.robots}`)
    const want = PRODUCTION + (p === '/' ? '/' : p)
    if (i.canonical !== want) issues.push(`canonical is ${i.canonical || '(none)'}, expected ${want}`)
    if (!i.title) issues.push('no <title>')
    if (i.desc.length < 50) issues.push(`description too short (${i.desc.length})`)
    if (i.h1 !== 1) issues.push(`${i.h1} H1 elements (want 1)`)
    if (i.textLen < 400) issues.push(`only ${i.textLen} characters of text in the raw HTML`)
    if (!/^https?:\/\//.test(i.ogImage)) issues.push('og:image missing or not absolute')
    if (i.types.includes('(invalid JSON)')) issues.push('invalid JSON-LD block')
    const count = (t) => i.types.filter((x) => x === t).length
    if (count('Person') !== 1) issues.push(`${count('Person')} Person nodes (want exactly 1)`)
    if (count('BreadcrumbList') > 1) issues.push(`${count('BreadcrumbList')} BreadcrumbList blocks`)
    if (count('Article') > 0) issues.push('Article markup present (should be BlogPosting)')
    const isArticle = /^\/blog\/\d+$/.test(p)
    if (isArticle) {
      if (count('BlogPosting') !== 1) issues.push(`${count('BlogPosting')} BlogPosting blocks (want 1)`)
      const bp = i.ld.find((d) => d['@type'] === 'BlogPosting')
      if (bp) {
        if (bp.author?.['@id'] !== PRODUCTION + '/#person') issues.push('BlogPosting author is not the #person node')
        if (!bp.datePublished) issues.push('BlogPosting has no datePublished')
        if (!bp.dateModified) issues.push('BlogPosting has no dateModified')
        if (!firstImage && /^https?:\/\//.test(String(bp.image || ''))) firstImage = bp.image
      }
    }
    if (p === '/about' && !i.types.includes('ProfilePage')) issues.push('no ProfilePage markup')
    /* Article links in the raw HTML. /blog must reach EVERY article (that is how a crawler that
       does not run JavaScript finds them); the homepage and /about must link at least one.
       A page prerendered without data says "No articles yet" instead, so flag that too. */
    const linked = new Set([...r.text.matchAll(/href="\/blog\/(\d+)"/g)].map((m) => '/blog/' + m[1]))
    if (p === '/blog' && articlePaths.length) {
      const missing = articlePaths.filter((a) => !linked.has(a))
      if (missing.length) issues.push(`does not link ${missing.length} of ${articlePaths.length} articles (${missing.slice(0, 3).join(', ')}${missing.length > 3 ? ', ...' : ''})`)
    }
    if ((p === '/' || p === '/about') && articlePaths.length && linked.size === 0) issues.push('links to no articles (prerendered without live data?)')
    if (articlePaths.length && /No articles yet/i.test(i.text || r.text.replace(/<[^>]+>/g, ' '))) issues.push('says "No articles yet" although the sitemap lists articles')
    if (p === '/') {
      const person = i.ld.find((d) => d['@type'] === 'Person')
      if (person) {
        if (person['@id'] !== PRODUCTION + '/#person') issues.push('Person @id is not https://frantzcoutard.com/#person')
        if (!/Founder/i.test(person.jobTitle || '')) issues.push('Person jobTitle is not Founder & CEO')
        if (!person.worksFor?.name) issues.push('Person has no worksFor')
        if (/fc-logo/.test(person.image || '') || !person.image) issues.push('Person image is the logo (or missing), not a portrait')
      }
    }
    if (titles.has(i.title)) issues.push(`same <title> as ${titles.get(i.title)}`)
    titles.set(i.title, p)
    ;(issues.length ? fail : pass)(area, issues.length ? issues.join('; ') : `200 | "${i.title.slice(0, 60)}" | 1 H1 | ${i.textLen} chars | ${i.types.join(',')}`)
  }

  /* 5. the first article's cover image: must be fetchable, an image, not noindexed */
  if (firstImage) {
    const img = await get(firstImage.replace(PRODUCTION, BASE), { binary: true })
    const ct = img.headers.get('content-type') || ''
    const xrt = img.headers.get('x-robots-tag') || ''
    if (img.status === 200 && /^image\//.test(ct) && !/noindex/i.test(xrt)) pass('article image', `${firstImage} -> 200 ${ct}`)
    else fail('article image', `${firstImage} -> HTTP ${img.status} ${ct}${xrt ? ' X-Robots-Tag: ' + xrt : ''}`)
    try {
      const path = new URL(firstImage).pathname
      if (rules.length && !robotsAllows(rules, path)) fail('article image', `robots.txt blocks ${path}`)
    } catch { /* ignore */ }
  } else {
    warn('article image', 'no article with an absolute BlogPosting image found to test')
  }

  /* 5b. favicon: the icon Google shows beside the site name. A grey globe in search results
         means Google could not fetch a usable one - so check every address we declare. */
  {
    const home = await get(BASE + '/')
    const declared = [...home.text.matchAll(/<link\s+rel="(?:icon|apple-touch-icon)"[^>]*href="([^"]+)"/gi)].map((m) => m[1])
    const paths = [...new Set(['/favicon.ico', ...declared])]
    for (const href of paths) {
      const u = href.startsWith('http') ? href : BASE + (href.startsWith('/') ? href : '/' + href)
      const r = await get(u, { binary: true })
      const ct = r.headers.get('content-type') || ''
      const path = (() => { try { return new URL(u).pathname } catch { return href } })()
      const blocked = rules.length && !robotsAllows(rules, path)
      if (r.status === 200 && /^image\/|icon/i.test(ct) && !blocked) pass('favicon', `${path} -> 200 ${ct}`)
      else fail('favicon', `${path} -> HTTP ${r.status} ${ct}${blocked ? ' (blocked by robots.txt)' : ''}`)
    }
    if (!declared.length) fail('favicon', 'no <link rel="icon"> in the homepage HTML')
  }

  /* 6. a missing article must be a real 404, not a blank 200 */
  const missing = await get(BASE + '/blog/999999')
  ;(missing.status === 404 ? pass : fail)('missing article', `/blog/999999 -> HTTP ${missing.status} (want 404)`)

  /* 7. staging (optional) */
  if (STAGING) {
    const s = await get(STAGING + '/', { binary: true })
    const loc = s.headers.get('location') || ''
    const xrt = s.headers.get('x-robots-tag') || ''
    if ([401, 403].includes(s.status)) pass('staging', `HTTP ${s.status}: locked behind authentication`)
    else if ([301, 308].includes(s.status) && loc.startsWith(PRODUCTION)) pass('staging', `HTTP ${s.status} -> ${loc}: redirected to production`)
    else if (s.status === 200 && /noindex/i.test(xrt)) warn('staging', `still publicly reachable, but sends X-Robots-Tag: ${xrt}. Fine for step 1 (let Google see the noindex); lock or redirect it afterwards`)
    else fail('staging', `HTTP ${s.status}, X-Robots-Tag: ${xrt || '(none)'}: indexable by Google`)
  } else {
    warn('staging', 'not checked (pass --staging=https://your-staging-host)')
  }
}

await main()

if (AS_JSON) {
  console.log(JSON.stringify({ base: BASE, checkedAt: new Date().toISOString(), results }, null, 2))
} else {
  console.log(`\nSEO verify: ${BASE}   ${new Date().toISOString()}\n`)
  for (const r of results) console.log(`${r.level.padEnd(4)}  ${r.area.padEnd(16)} ${r.msg}`)
  const c = (l) => results.filter((r) => r.level === l).length
  console.log(`\n${c('PASS')} passed, ${c('WARN')} warnings, ${c('FAIL')} failed`)
}
process.exit(results.some((r) => r.level === 'FAIL') ? 1 : 0)
