import { useCallback, useEffect, useRef, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { api } from '../lib/api'
import { useSeo } from '../hooks/useSeo'
import { PERSON_ID, SITE_ORIGIN } from '../lib/seoIdentity'
import { PHOTO_CATEGORIES, photoDateLabel, type GalleryPhoto, type PhotosPayload } from '../lib/photos'

const TITLE = 'Frantz Coutard | Official Photography & Media Gallery'
const DESCRIPTION = 'Explore official photographs of Frantz Coutard, including executive portraits, technology innovation, awards, community initiatives and media appearances.'

const abs = (p: string) => (/^https?:\/\//i.test(p) ? p : `${SITE_ORIGIN}${p.startsWith('/') ? '' : '/'}${p}`)
/* Grid thumbnails are at most ~400px wide on screen, the lightbox picture up to the viewport. */
const GRID_SIZES = '(max-width: 600px) 100vw, (max-width: 1000px) 50vw, 360px'
const BOX_SIZES = '(max-width: 900px) 100vw, 960px'

function Figure({ p, index, onOpen }: { p: GalleryPhoto; index: number; onOpen: (id: number) => void }) {
  return (
    <figure className="photo-card reveal in">
      <button type="button" className="photo-card__open" onClick={() => onOpen(p.id)} aria-label={`View larger: ${p.title || p.alt}`}>
        <img
          src={p.src}
          srcSet={p.srcset || undefined}
          sizes={p.srcset ? GRID_SIZES : undefined}
          alt={p.alt}
          width={p.width || undefined}
          height={p.height || undefined}
          loading={index < 3 ? 'eager' : 'lazy'}
          decoding="async"
        />
      </button>
      <figcaption>
        <strong>{p.caption || p.title}</strong>
        {(p.credit || p.date) && (
          <span className="photo-card__meta">
            {[photoDateLabel(p.date), p.credit && `Photo: ${p.credit}`].filter(Boolean).join(' · ')}
          </span>
        )}
      </figcaption>
    </figure>
  )
}

/* Accessible lightbox: a modal dialog, Escape closes, arrow keys move, focus goes in and returns. */
function Lightbox({ photos, index, onClose, onMove }: { photos: GalleryPhoto[]; index: number; onClose: () => void; onMove: (d: number) => void }) {
  const p = photos[index]
  const closeRef = useRef<HTMLButtonElement | null>(null)
  useEffect(() => {
    const opener = document.activeElement as HTMLElement | null
    closeRef.current?.focus()
    const prevOverflow = document.body.style.overflow
    document.body.style.overflow = 'hidden'
    return () => { document.body.style.overflow = prevOverflow; opener?.focus?.() }
  }, [])
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose()
      else if (e.key === 'ArrowRight') onMove(1)
      else if (e.key === 'ArrowLeft') onMove(-1)
      else if (e.key === 'Tab') {
        // Keep keyboard focus inside the dialog.
        const f = Array.from(document.querySelectorAll<HTMLElement>('.photo-box button')).filter((x) => !x.hasAttribute('disabled'))
        if (!f.length) return
        const first = f[0], last = f[f.length - 1]
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus() }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus() }
      }
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [onClose, onMove])
  if (!p) return null
  return (
    <div className="photo-box-overlay" onClick={(e) => e.target === e.currentTarget && onClose()}>
      <div className="photo-box" role="dialog" aria-modal="true" aria-label={p.title || p.alt}>
        <button ref={closeRef} type="button" className="photo-box__close" onClick={onClose} aria-label="Close photo">
          <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" strokeWidth={2} aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
        </button>
        {photos.length > 1 && (
          <>
            <button type="button" className="photo-box__nav photo-box__nav--prev" onClick={() => onMove(-1)} aria-label="Previous photo">‹</button>
            <button type="button" className="photo-box__nav photo-box__nav--next" onClick={() => onMove(1)} aria-label="Next photo">›</button>
          </>
        )}
        <img src={p.src} srcSet={p.srcset || undefined} sizes={p.srcset ? BOX_SIZES : undefined} alt={p.alt} width={p.width || undefined} height={p.height || undefined} decoding="async" />
        <div className="photo-box__caption" aria-live="polite">
          <strong>{p.caption || p.title}</strong>
          {p.description && <p>{p.description}</p>}
          <span>{[p.category_label, photoDateLabel(p.date), p.credit && `Photo: ${p.credit}`].filter(Boolean).join(' · ')}</span>
          <span className="photo-box__count">{index + 1} / {photos.length}</span>
        </div>
      </div>
    </div>
  )
}

export default function Photos() {
  const [data, setData] = useState<PhotosPayload | null>(null)
  const [failed, setFailed] = useState(false)
  const [params, setParams] = useSearchParams()
  const [openId, setOpenId] = useState<number | null>(null)

  useEffect(() => {
    let live = true
    api.get<PhotosPayload>('photos').then((d) => { if (live) setData(d) }).catch(() => { if (live) setFailed(true) })
    return () => { live = false }
  }, [])
  useEffect(() => { window.scrollTo(0, 0) }, [])

  const categories = data?.categories?.length ? data.categories : PHOTO_CATEGORIES
  const photos = data?.photos ?? []
  const active = categories.some((c) => c.key === params.get('category')) ? (params.get('category') as string) : ''
  const counts = Object.fromEntries(categories.map((c) => [c.key, photos.filter((p) => p.category === c.key).length]))
  /* "All" shows every photo grouped under its category heading, all in the page HTML - nothing
     waits behind a click. Picking a category narrows the view to that one section. */
  const visibleCats = categories.filter((c) => counts[c.key] > 0 && (!active || c.key === active))
  const shown = visibleCats.flatMap((c) => photos.filter((p) => p.category === c.key))
  const openIndex = openId === null ? -1 : shown.findIndex((p) => p.id === openId)

  const move = useCallback((d: number) => {
    setOpenId((cur) => {
      const i = shown.findIndex((p) => p.id === cur)
      if (i < 0 || !shown.length) return cur
      return shown[(i + d + shown.length) % shown.length].id
    })
  }, [shown])

  useSeo({
    title: 'Official Photography & Media Gallery',   // breadcrumb label; the <title> itself is fullTitle below
    fullTitle: TITLE,
    description: DESCRIPTION,
    image: photos[0]?.src || '/assets/awards/frantz-coutard.webp',
    imageAlt: photos[0]?.alt,
    // A gallery with nothing in it is not a page worth indexing; it opens up the day the first photo is published.
    noindex: data !== null && photos.length === 0,
    jsonLd: {
      '@context': 'https://schema.org',
      '@type': 'ImageGallery',
      '@id': `${SITE_ORIGIN}/photos#gallery`,
      url: `${SITE_ORIGIN}/photos`,
      name: 'Frantz Coutard — Official Photography & Media Gallery',
      about: { '@id': PERSON_ID },
      mainEntity: photos.map((p) => ({
        '@type': 'ImageObject',
        contentUrl: abs(p.src),
        url: abs(p.src),
        name: p.title || p.caption,
        caption: p.caption,
        description: p.description || p.caption,
        ...(p.credit ? { creditText: p.credit } : {}),
        ...(p.date ? { dateCreated: p.date } : {}),
        ...(p.width ? { width: p.width, height: p.height } : {}),
      })),
    },
  })

  const setCategory = (key: string) => {
    const next = new URLSearchParams(params)
    if (key) next.set('category', key); else next.delete('category')
    setParams(next, { replace: true })
  }

  return (
    <main className="page">
      <section className="page-hero">
        <div className="wrap" style={{ textAlign: 'center' }}>
          <div className="eyebrow reveal in">Photography</div>
          <h1 className="page-hero__title gold-text reveal in" style={{ margin: '14px auto 10px' }}>Frantz Coutard — Official Photography &amp; Media Gallery</h1>
          <p className="page-hero__lead reveal in d1" style={{ margin: '0 auto' }}>
            Explore selected photographs documenting my entrepreneurial journey, technology innovations, professional recognition and community leadership.
          </p>
          <p className="reveal in d1" style={{ margin: '12px auto 0', fontSize: 14, color: 'var(--muted)', maxWidth: 640 }}>
            See also <Link to="/about">About Frantz</Link>, <Link to="/awards">Awards &amp; Recognition</Link>, <Link to="/references">Press &amp; Public Records</Link> and the <Link to="/media">Media Center</Link>.
          </p>
          {photos.length > 0 && (
            <nav className="ref-jump photo-filter reveal in d2" aria-label="Filter photographs by category">
              <button type="button" className={!active ? 'is-active' : ''} aria-pressed={!active} onClick={() => setCategory('')}>All ({photos.length})</button>
              {categories.filter((c) => counts[c.key] > 0).map((c) => (
                <button key={c.key} type="button" className={active === c.key ? 'is-active' : ''} aria-pressed={active === c.key} onClick={() => setCategory(c.key)}>
                  {c.label} ({counts[c.key]})
                </button>
              ))}
            </nav>
          )}
        </div>
      </section>

      {data === null && !failed && (
        <section className="block"><div className="wrap" style={{ textAlign: 'center', color: 'var(--muted)' }}>Loading photographs…</div></section>
      )}
      {(failed || (data !== null && photos.length === 0)) && (
        <section className="block">
          <div className="wrap" style={{ textAlign: 'center', maxWidth: 640 }}>
            <p className="sub">{failed ? 'The gallery could not be loaded right now. Please try again shortly.' : 'Official photographs are being added to this gallery. Please check back soon.'}</p>
            <p className="sub">Meanwhile, see the <Link to="/media">Media Center</Link> and the <Link to="/awards">Awards &amp; Recognition</Link> page.</p>
          </div>
        </section>
      )}

      {visibleCats.map((c, i) => {
        const list = photos.filter((p) => p.category === c.key)
        return (
          <div key={c.key}>
            {i > 0 && <div className="wrap"><div className="sec-divider" /></div>}
            <section className={`block${i % 2 === 0 ? ' block--alt' : ''}`} id={c.key}>
              <div className="wrap">
                <div className="block__head reveal">
                  <div className="section-title"><span className="ln l" /><h2 className="gold-text">{c.label}</h2><span className="ln r" /></div>
                  <p className="sub">{c.description}</p>
                </div>
                <div className="photo-grid">
                  {list.map((p) => <Figure key={p.id} p={p} index={shown.indexOf(p)} onOpen={setOpenId} />)}
                </div>
              </div>
            </section>
          </div>
        )
      })}

      {openIndex >= 0 && <Lightbox photos={shown} index={openIndex} onClose={() => setOpenId(null)} onMove={move} />}
    </main>
  )
}
