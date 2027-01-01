import { useEffect, useState } from 'react'
import { Link, useLocation } from 'react-router-dom'
import { useSeo } from '../hooks/useSeo'
import { api, type PressItem } from '../lib/api'
import { PERSON_ID, SITE_ORIGIN } from '../lib/seoIdentity'
import {
  GROUP_META, dedupeByUrl, documentedTimeline, externalRefs,
  type ExternalRef, type RefGroup,
} from '../lib/references'

const GROUPS: RefGroup[] = ['government', 'media', 'directory']

const dateText = (iso: string) => {
  const [y, m, d] = iso.split('-').map(Number)
  return new Date(y, (m || 1) - 1, d || 1).toLocaleDateString('en-US', { year: 'numeric', month: 'long', ...(d ? { day: 'numeric' } : {}) })
}

const fromApi = (p: PressItem): ExternalRef => ({
  id: p.ref_key || `press-${p.id}`,
  group: p.ref_group as RefGroup,
  title: p.title,
  source: p.source_name || '',
  dateLabel: p.date_label || (p.published_on ? dateText(p.published_on) : undefined),
  iso: p.published_on || undefined,
  description: p.description || '',
  url: p.url || '',
  cta: p.cta || 'View Original Source',
  verified: true,
})

const sourceHost = (url: string) => {
  try { return new URL(url).hostname.replace(/^www\./, '') } catch { return url }
}

function RefCard({ r }: { r: ExternalRef }) {
  return (
    <article className="platform glass ref-card reveal" id={r.id}>
      {r.source && <span className="platform__tag">{r.source}</span>}
      {r.dateLabel && (
        <time className="ref-card__date" dateTime={r.iso}>{r.dateLabel}</time>
      )}
      <h3>{r.title}</h3>
      {r.description && <p>{r.description}</p>}
      <div className="ref-card__actions">
        <a
          className="btn btn--solid btn--sm"
          href={r.url}
          target="_blank"
          rel="noopener noreferrer"
          aria-label={`${r.cta}: ${r.title} (opens ${sourceHost(r.url)} in a new tab)`}
        >
          {r.cta}
          <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" strokeWidth={2} aria-hidden="true"><path d="M7 17L17 7M9 7h8v8" /></svg>
        </a>
        <span className="ref-card__host">{sourceHost(r.url)}</span>
      </div>
    </article>
  )
}

export default function References() {
  const { hash } = useLocation()
  /* Entries are managed in Admin → Press & Records. The bundled list is what shows until
     they arrive, and what stays if the API cannot be reached. */
  const [refs, setRefs] = useState<ExternalRef[]>(externalRefs)
  useEffect(() => {
    api.get<{ items: PressItem[] }>('references')
      .then((d) => { if (Array.isArray(d.items)) setRefs(dedupeByUrl(d.items.map(fromApi))) })
      .catch(() => {})
  }, [])

  useSeo({
    title: 'Press, Recognition & Public Records',
    description: 'Documented professional timeline of Frantz Coutard from 2018 to today: government recognitions, published interviews and business directory references, each linked to its original source.',
    image: '/assets/awards/frantz-coutard.webp',
    jsonLd: {
      '@context': 'https://schema.org',
      '@type': 'CollectionPage',
      '@id': `${SITE_ORIGIN}/references#page`,
      url: `${SITE_ORIGIN}/references`,
      name: 'Press, Recognition & Public Records — Frantz Coutard',
      about: { '@id': PERSON_ID },
      mainEntity: {
        '@type': 'ItemList',
        itemListElement: refs.map((r, i) => ({
          '@type': 'ListItem',
          position: i + 1,
          name: r.title,
          url: r.url,
        })),
      },
    },
  })

  useEffect(() => {
    window.scrollTo(0, 0)
    if (hash) {
      const t = window.setTimeout(() => document.getElementById(hash.slice(1))?.scrollIntoView({ behavior: 'smooth', block: 'start' }), 400)
      return () => window.clearTimeout(t)
    }
  }, [hash])

  const timeline = documentedTimeline.filter((t) => refs.some((r) => r.id === t.ref)).sort((a, b) => a.iso.localeCompare(b.iso))

  return (
    <main className="page">
      <section className="page-hero">
        <div className="wrap" style={{ textAlign: 'center' }}>
          <div className="eyebrow reveal in">Public Record</div>
          <h1 className="page-hero__title gold-text reveal in" style={{ margin: '14px auto 10px' }}>Press, Recognition &amp; Public Records</h1>
          <p className="page-hero__lead reveal in d1" style={{ margin: '0 auto' }}>
            A documented professional timeline of Frantz Coutard from 2018 to the present. Every entry links to the original source, so nothing here has to be taken on our word.
          </p>
          <p className="reveal in d1" style={{ margin: '12px auto 0', fontSize: 14, color: 'var(--muted)', maxWidth: 640 }}>
            See also <Link to="/awards">Awards &amp; Recognition</Link>, the <Link to="/media">Media Center</Link>, the <Link to="/photos">Photo Gallery</Link> and the <Link to="/about#milestones">biography timeline</Link>.
          </p>
          <nav className="ref-jump reveal in d2" aria-label="Jump to a section">
            {GROUPS.map((g) => <a key={g} href={`#${GROUP_META[g].id}`}>{GROUP_META[g].heading}</a>)}
          </nav>
        </div>
      </section>

      <section className="block" id="timeline">
        <div className="wrap">
          <div className="block__head reveal">
            <div className="section-title"><span className="ln l" /><h2 className="gold-text">Documented Timeline</h2><span className="ln r" /></div>
            <p className="sub">Only moments that a linked source states. Select one to jump to its source.</p>
          </div>
          <ol className="ref-timeline reveal">
            {timeline.map((t) => (
              <li key={`${t.iso}-${t.ref}`}>
                <a href={`#${t.ref}`}>
                  <b>{t.when}</b>
                  <span>{t.text}</span>
                </a>
              </li>
            ))}
          </ol>
        </div>
      </section>

      {GROUPS.map((g, i) => (
        <div key={g}>
          <div className="wrap"><div className="sec-divider" /></div>
          <section className={`block${i % 2 === 0 ? ' block--alt' : ''}`} id={GROUP_META[g].id}>
            <div className="wrap">
              <div className="block__head reveal">
                <div className="section-title"><span className="ln l" /><h2 className="gold-text">{GROUP_META[g].heading}</h2><span className="ln r" /></div>
                <p className="sub">{GROUP_META[g].sub}</p>
              </div>
              <div className="platform-grid ref-grid">
                {refs.filter((r) => r.group === g).map((r) => <RefCard key={r.id} r={r} />)}
              </div>
            </div>
          </section>
        </div>
      ))}
    </main>
  )
}
