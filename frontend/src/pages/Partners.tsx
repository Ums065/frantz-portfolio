import { useEffect, useState, type ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { api, type PartnersPayload, type PartnerRow, type PartnerPage, type PartnerImpact, type PartnerEvent } from '../lib/api'
import { useSeo } from '../hooks/useSeo'
import { PERSON_REF, SITE_ORIGIN } from '../lib/seoIdentity'

/* /partner — "Partnerships & Strategic Collaborations".
   Only records the owner has approved reach this page (the API filters them), and every
   section hides itself when it has nothing approved to show: no placeholders, no counters
   without a source, no prospective partners. Black and gold, using the site tokens from design.css. */

const SEO_TITLE = 'Partnerships & Community Impact – Frantz Coutard'
const SEO_DESC = 'Discover Frantz Coutard’s business collaborations, community partnerships, corporate sponsors and initiatives advancing technology, entrepreneurship and community empowerment.'

/* Shown until (or if) the API answers; identical to the server defaults so the page is never
   blank and a crawler that renders before the fetch settles still reads the real copy. */
const FALLBACK: PartnerPage = {
  hero: {
    headline: 'Powerful Partnerships. Meaningful Impact.',
    subtext: 'Connecting businesses, institutions and communities to create opportunities, advance innovation and make a lasting difference.',
    image: '',
  },
  intro: {
    heading: 'Partnerships & Strategic Collaborations',
    text: '',
    paragraphs: [
      'I believe meaningful progress happens when the right people and organizations work together. Throughout my entrepreneurial journey, I have collaborated with businesses, community organizations, educational institutions and corporate sponsors to advance technological innovation, entrepreneurship and community empowerment.',
      'Through TREND CATCH NETWORK INC., TrendCatch Gives Back Inc. and my personal initiatives, I continue to develop opportunities that connect commercial success with meaningful community impact. This page recognizes organizations that have contributed to our initiatives, participated in our programs or helped bring our vision to life.',
    ],
    quote: 'Partnership is not simply about placing a logo on a website. It is about what we accomplish together.',
    quote_author: 'Frantz Coutard',
  },
  impact: [],
  cta: {
    title: 'Become a Partner',
    text: 'We welcome opportunities to collaborate with organizations that share our commitment to innovation, entrepreneurship, education and community development. Together, we can build solutions, create opportunities and strengthen the communities we serve.',
    button_label: 'Explore Partnership Opportunities',
    button_link: '/contact',
  },
}

const CSS = `
.opartners{background:var(--bg,#0B0B0B);color:var(--ivory,#F5EFE6);font-family:var(--f-body,Inter,system-ui,sans-serif);padding-top:84px;}
.opartners .owrap{max-width:var(--maxw,1320px);margin:0 auto;padding:0 40px;}
.opartners h1,.opartners h2,.opartners h3{font-family:var(--f-serif,Cinzel,Georgia,serif);}
.opartners .oeyebrow{font-size:12px;font-weight:600;letter-spacing:.32em;text-transform:uppercase;color:var(--gold,#C9A84C);}
/* same look as the site's .btn--solid */
.opartners .obtn{display:inline-flex;align-items:center;justify-content:center;gap:10px;border-radius:10px;padding:15px 26px;font-weight:600;font-size:12.5px;letter-spacing:.14em;text-transform:uppercase;text-decoration:none;cursor:pointer;border:1px solid transparent;text-align:center;line-height:1.4;max-width:100%;transition:all .35s var(--ease,ease);}
.opartners .obtn--gold{background:var(--gold-grad,linear-gradient(180deg,#F6E2A8,#EBC96B 38%,#C9A84C 62%,#8A6A2F));color:#1a1408;}
.opartners .obtn--gold:hover{box-shadow:0 12px 38px -8px rgba(240,192,96,.55);filter:brightness(1.06);transform:translateY(-2px);}
.opartners a:focus-visible,.opartners .obtn:focus-visible{outline:3px solid var(--gold-light,#F5D48A);outline-offset:3px;border-radius:6px;}
/* hero */
.opartners .ohero{position:relative;overflow:hidden;background:radial-gradient(120% 90% at 12% 0%,rgba(201,168,76,.10),transparent 55%),radial-gradient(80% 70% at 100% 100%,rgba(15,91,58,.10),transparent 60%);border-bottom:1px solid var(--line,rgba(201,168,76,.16));}
.opartners .ohero__bg{position:absolute;inset:0;background-size:cover;background-position:center;opacity:.22;}
.opartners .ohero__in{position:relative;padding:70px 0 72px;max-width:860px;}
.opartners .ohero__headline{font-family:var(--f-poster,Anton,Impact,sans-serif);text-transform:uppercase;font-weight:400;font-size:clamp(34px,7vw,84px);line-height:.98;letter-spacing:.01em;margin:16px 0 0;overflow-wrap:break-word;background:var(--gold-grad,linear-gradient(180deg,#F6E2A8,#C9A84C));-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent;color:var(--gold,#C9A84C);filter:drop-shadow(0 6px 30px rgba(201,168,76,.22));}
.opartners .ohero__rule{width:72px;height:2px;border-radius:2px;background:linear-gradient(90deg,var(--gold,#C9A84C),transparent);margin:26px 0;}
.opartners .ohero__sub{color:#cfc9bd;font-size:17px;line-height:1.75;max-width:620px;margin:0 0 30px;}
/* intro */
.opartners .osection{padding:64px 0;}
.opartners .osection--alt{background:var(--bg-2,#11110E);border-top:1px solid var(--line,rgba(201,168,76,.16));border-bottom:1px solid var(--line,rgba(201,168,76,.16));}
.opartners .ointro{max-width:800px;}
.opartners .ointro h1{color:var(--ivory,#F5EFE6);font-weight:700;text-transform:uppercase;letter-spacing:.1em;font-size:clamp(24px,3.6vw,38px);line-height:1.25;margin:12px 0 22px;}
.opartners .ointro p{color:#cfc9bd;font-size:16.5px;line-height:1.8;margin:0 0 18px;}
.opartners .oquote{margin:30px 0 0;padding:6px 0 6px 22px;border-left:3px solid var(--gold,#C9A84C);}
.opartners .oquote p{color:var(--ivory,#F5EFE6);font-family:var(--f-serif,Cinzel,Georgia,serif);font-size:clamp(18px,2.4vw,22px);line-height:1.6;font-style:italic;margin:0 0 8px;}
.opartners .oquote cite{color:var(--gold,#C9A84C);font-style:normal;font-weight:600;font-size:13px;letter-spacing:.14em;text-transform:uppercase;}
/* section heads */
.opartners .ohead{margin-bottom:28px;max-width:760px;}
.opartners .ohead h2{font-weight:700;text-transform:uppercase;letter-spacing:.14em;font-size:clamp(20px,2.8vw,30px);margin:10px 0 10px;background:var(--gold-grad,linear-gradient(180deg,#F6E2A8,#C9A84C));-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent;color:var(--gold,#C9A84C);}
.opartners .ohead p{color:var(--muted,#B6B0A2);font-size:14.5px;line-height:1.65;margin:0;}
/* cards (glass, like the rest of the site) */
.opartners .ogrid{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:18px;list-style:none;margin:0;padding:0;}
.opartners .ogrid--feat{grid-template-columns:repeat(auto-fill,minmax(320px,1fr));}
.opartners .ocard{background:linear-gradient(180deg,rgba(40,34,18,.42),rgba(12,11,8,.62));border:1px solid var(--glass-edge,rgba(201,168,76,.20));border-radius:16px;padding:22px;display:flex;flex-direction:column;gap:8px;height:100%;transition:transform .5s var(--ease,ease),box-shadow .5s var(--ease,ease),border-color .5s var(--ease,ease);}
.opartners .ocard:hover{transform:translateY(-4px);border-color:rgba(240,192,96,.55);box-shadow:0 22px 60px -20px rgba(15,91,58,.22),0 0 0 1px rgba(201,168,76,.28);}
.opartners .ocard--feat{border-color:rgba(240,192,96,.42);background:linear-gradient(160deg,rgba(201,168,76,.12),rgba(12,11,8,.62));}
.opartners .ocard__logo{display:flex;align-items:center;margin-bottom:10px;}
.opartners .ocard__logo img{max-height:150px;max-width:min(100%,320px);width:auto;height:auto;min-height:110px;object-fit:contain;background:#fff;border-radius:12px;padding:10px;}
.opartners .ocard__role{align-self:flex-start;font-size:11px;font-weight:700;letter-spacing:.1em;text-transform:uppercase;color:var(--gold-light,#F5D48A);background:rgba(201,168,76,.08);border:1px solid var(--line,rgba(201,168,76,.16));border-radius:999px;padding:4px 12px;}
.opartners .ocard__name{color:var(--ivory,#F5EFE6);font-weight:700;font-size:18px;line-height:1.3;margin:0;font-family:var(--f-body,Inter,system-ui,sans-serif);}
.opartners .ocard__name a{color:inherit;text-decoration:none;border-bottom:1px solid rgba(201,168,76,.5);}
.opartners .ocard__name a:hover{color:var(--gold-light,#F5D48A);}
.opartners .ocard__init{color:#cfc9bd;font-size:14px;line-height:1.6;margin:0;}
.opartners .ocard__meta{display:flex;flex-wrap:wrap;gap:8px;margin-top:auto;padding-top:10px;color:var(--muted-dim,#807768);font-size:12.5px;}
.opartners .obadge{font-size:11px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;border-radius:6px;padding:3px 8px;border:1px solid rgba(255,255,255,.18);color:var(--muted,#B6B0A2);}
.opartners .obadge--planned{border-color:rgba(240,196,80,.55);color:var(--gold-light,#F5D48A);}
.opartners .obadge--completed{border-color:rgba(143,191,150,.55);color:var(--green-bright,#8FBF96);}
.opartners .oevents{list-style:none;margin:6px 0 0;padding:0;display:flex;flex-direction:column;gap:0;border-top:1px solid var(--line,rgba(201,168,76,.16));}
.opartners .oevents li{padding:11px 0;border-bottom:1px solid var(--line,rgba(201,168,76,.16));display:flex;flex-direction:column;gap:5px;}
.opartners .oevents__t{color:var(--ivory,#F5EFE6);font-size:14px;line-height:1.5;font-weight:600;}
.opartners .oevents__m{display:flex;flex-wrap:wrap;align-items:center;gap:8px;color:var(--muted-dim,#807768);font-size:12.5px;}
.opartners .oevents__h{font-size:11px;font-weight:700;letter-spacing:.14em;text-transform:uppercase;color:var(--gold,#C9A84C);margin:10px 0 0;}
.opartners .onote{color:var(--muted-dim,#807768);font-size:13px;line-height:1.6;margin:22px 0 0;max-width:760px;}
.opartners .osr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;}
/* impact */
.opartners .oimpact{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:16px;list-style:none;margin:0;padding:0;}
.opartners .oimpact li{background:linear-gradient(180deg,rgba(40,34,18,.42),rgba(12,11,8,.62));border:1px solid var(--glass-edge,rgba(201,168,76,.20));border-radius:16px;padding:22px 20px;}
.opartners .oimpact__val{font-family:var(--f-poster,Anton,Impact,sans-serif);font-size:clamp(32px,4.4vw,46px);line-height:1.05;background:var(--gold-grad,linear-gradient(180deg,#F6E2A8,#C9A84C));-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent;color:var(--gold,#C9A84C);}
.opartners .oimpact__lbl{color:#cfc9bd;font-size:14px;margin:8px 0 10px;line-height:1.4;}
/* CTA */
.opartners .octa{background:radial-gradient(100% 140% at 0% 0%,rgba(201,168,76,.10),transparent 60%),var(--bg-2,#11110E);border-top:1px solid var(--line,rgba(201,168,76,.16));}
.opartners .octa__in{display:flex;align-items:center;justify-content:space-between;gap:28px;flex-wrap:wrap;padding-top:56px;padding-bottom:56px;}
.opartners .octa h2{font-weight:700;text-transform:uppercase;letter-spacing:.14em;font-size:clamp(20px,2.8vw,28px);margin:0 0 10px;color:var(--ivory,#F5EFE6);}
.opartners .octa p{color:#cfc9bd;font-size:15.5px;line-height:1.7;max-width:640px;margin:0;}
@media(max-width:900px){.opartners .owrap{padding:0 28px;}}
@media(max-width:700px){
  .opartners .owrap{padding:0 18px;}
  .opartners{padding-top:70px;}
  .opartners .ohero__in{padding:48px 0 52px;}
  .opartners .ohero__sub{font-size:16px;}
  .opartners .osection{padding:46px 0;}
  .opartners .ogrid,.opartners .ogrid--feat{grid-template-columns:1fr;}
  .opartners .obtn{width:100%;}
}
`

const yearLabel = (p: PartnerRow): string => {
  const a = (p.partner_since || '').trim(); const b = (p.end_date || '').trim()
  return a && b && a !== b ? `${a}–${b}` : a || b
}

function ExtLink({ href, children }: { href: string; children: ReactNode }) {
  return (
    <a href={href} target="_blank" rel="noopener noreferrer">
      {children}<span className="osr"> (opens in a new tab)</span>
    </a>
  )
}

/* "2026-11-22" -> "Nov 22, 2026"; a bare year stays a year. */
const eventDate = (d: string | null): string => {
  if (!d) return ''
  const m = d.match(/^(\d{4})-(\d{2})-(\d{2})$/)
  if (!m) return d
  return new Date(Date.UTC(+m[1], +m[2] - 1, +m[3])).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' })
}

function EventList({ events }: { events: PartnerEvent[] }) {
  return (
    <>
      <p className="oevents__h">{events.length === 1 ? 'Event' : `${events.length} events`}</p>
      <ul className="oevents">
        {events.map((e, i) => (
          <li key={e.id ?? i}>
            <span className="oevents__t">{e.title}</span>
            {(!!e.event_date || !!e.role || !!e.status) && (
              <span className="oevents__m">
                {e.event_date && <span>{eventDate(e.event_date)}</span>}
                {e.role && <span>{e.role}</span>}
                {e.status && <span className={`obadge obadge--${e.status}`}>{e.status === 'planned' ? 'Planned' : 'Completed'}</span>}
              </span>
            )}
          </li>
        ))}
      </ul>
    </>
  )
}

function PartnerCard({ p, feat }: { p: PartnerRow; feat?: boolean }) {
  const year = yearLabel(p)
  const events = p.events || []
  return (
    <li>
      <article className={`ocard${feat ? ' ocard--feat' : ''}`}>
        {p.logo_url && (
          <div className="ocard__logo">
            <img src={p.logo_url} alt={`${p.name} logo`} width={320} height={150} loading="lazy" decoding="async" />
          </div>
        )}
        {p.partner_type && <span className="ocard__role">{p.partner_type}</span>}
        <h3 className="ocard__name">{p.website ? <ExtLink href={p.website}>{p.name}</ExtLink> : p.name}</h3>
        {p.blurb && <p className="ocard__init">{p.blurb}</p>}
        {events.length > 0
          ? <EventList events={events} />
          : p.initiative && <p className="ocard__init">{p.initiative}</p>}
        {((!events.length && (!!year || !!p.initiative_status)) || !!p.is_historical) && (
          <div className="ocard__meta">
            {!events.length && year && <span>{year}</span>}
            {!events.length && p.initiative_status && <span className={`obadge obadge--${p.initiative_status}`}>{p.initiative_status === 'planned' ? 'Planned' : 'Completed'}</span>}
            {!!p.is_historical && <span className="obadge">Historical</span>}
          </div>
        )}
      </article>
    </li>
  )
}

function Section({ id, eyebrow, title, intro, alt, children }: { id: string; eyebrow: string; title: string; intro?: string; alt?: boolean; children: ReactNode }) {
  return (
    <section className={`osection${alt ? ' osection--alt' : ''}`} aria-labelledby={`${id}-h`}>
      <div className="owrap">
        <div className="ohead">
          <span className="oeyebrow">{eyebrow}</span>
          <h2 id={`${id}-h`}>{title}</h2>
          {intro && <p>{intro}</p>}
        </div>
        {children}
      </div>
    </section>
  )
}

function ImpactItem({ i }: { i: PartnerImpact }) {
  return (
    <li>
      <div className="oimpact__val">{i.value}</div>
      <div className="oimpact__lbl">{i.label}</div>
      {(i.status || i.as_of) && (
        <div className="ocard__meta" style={{ paddingTop: 0 }}>
          {i.status && <span className={`obadge obadge--${i.status}`}>{i.status === 'planned' ? 'Planned' : 'Completed'}</span>}
          {i.as_of && <span>{i.as_of}</span>}
        </div>
      )}
    </li>
  )
}

export default function Partners() {
  const [data, setData] = useState<PartnersPayload | null>(null)
  useEffect(() => { window.scrollTo(0, 0); api.get<PartnersPayload>('partners').then(setData).catch(() => setData(null)) }, [])

  const page: PartnerPage = data?.page && data.page.hero ? data.page : FALLBACK
  const paras = page.intro.paragraphs?.length ? page.intro.paragraphs : FALLBACK.intro.paragraphs
  const all = data?.partners || []
  const inCat = (c: string) => all.filter((p) => (p.category || 'community') === c)
  const featured = inCat('featured'); const community = inCat('community')
  const tech = inCat('technology'); const affiliated = inCat('affiliated')
  const impact = page.impact || []

  /* Structured data is deliberately thin: the page and its author. Partner names, sponsorships
     and impact figures are not encoded, so nothing unverified can appear as a machine-readable claim. */
  useSeo({
    title: 'Partnerships & Community Impact',
    fullTitle: SEO_TITLE,
    description: SEO_DESC,
    jsonLd: {
      '@context': 'https://schema.org',
      '@type': 'WebPage',
      '@id': `${SITE_ORIGIN}/partner#webpage`,
      url: `${SITE_ORIGIN}/partner`,
      name: SEO_TITLE,
      description: SEO_DESC,
      inLanguage: 'en-US',
      isPartOf: { '@type': 'WebSite', '@id': `${SITE_ORIGIN}/#website`, url: `${SITE_ORIGIN}/` },
      author: PERSON_REF,
    },
  })

  const cta = page.cta
  const ctaLink = cta.button_link || '/contact'
  const CtaButton = ({ label }: { label: string }) => ctaLink.startsWith('/')
    ? <Link className="obtn obtn--gold" to={ctaLink}>{label} →</Link>
    : <a className="obtn obtn--gold" href={ctaLink} target="_blank" rel="noopener noreferrer">{label} →</a>

  return (
    <main className="opartners" id="main-content">
      <style>{CSS}</style>

      <header className="ohero">
        {page.hero.image && <div className="ohero__bg" aria-hidden="true" style={{ backgroundImage: `url("${page.hero.image}")` }} />}
        <div className="owrap">
          <div className="ohero__in">
            <span className="oeyebrow">Partnerships</span>
            <p className="ohero__headline">{page.hero.headline}</p>
            <div className="ohero__rule" />
            <p className="ohero__sub">{page.hero.subtext}</p>
            <CtaButton label={cta.title || 'Become a Partner'} />
          </div>
        </div>
      </header>

      <section className="osection" aria-labelledby="opt-intro-h">
        <div className="owrap">
          <div className="ointro">
            <span className="oeyebrow">About this page</span>
            <h1 id="opt-intro-h">{page.intro.heading}</h1>
            {paras.map((t, i) => <p key={i}>{t}</p>)}
            {page.intro.quote && (
              <blockquote className="oquote">
                <p>&ldquo;{page.intro.quote}&rdquo;</p>
                {page.intro.quote_author && <cite>— {page.intro.quote_author}</cite>}
              </blockquote>
            )}
          </div>
        </div>
      </section>

      {featured.length > 0 && (
        <Section id="opt-featured" eyebrow="Featured relationships" title="Sponsors & Event Hosts" alt
          intro="Organizations that supported or hosted specific initiatives. Each role is tied to the event named on its card.">
          <ul className="ogrid ogrid--feat">{featured.map((p) => <PartnerCard key={p.id} p={p} feat />)}</ul>
        </Section>
      )}

      {community.length > 0 && (
        <Section id="opt-community" eyebrow="Community partners" title="Community Partners"
          intro="Organizations that took part in our community programs. Roles are specific to the initiative and year shown.">
          <ul className="ogrid">{community.map((p) => <PartnerCard key={p.id} p={p} />)}</ul>
        </Section>
      )}

      {tech.length > 0 && (
        <Section id="opt-tech" eyebrow="Technology & commercial" title="Technology Clients & Collaborations" alt
          intro="Businesses and institutions we have worked with on technology and digital signage. These are client or collaboration relationships, not sponsorships.">
          <ul className="ogrid">{tech.map((p) => <PartnerCard key={p.id} p={p} />)}</ul>
        </Section>
      )}

      {affiliated.length > 0 && (
        <Section id="opt-affiliated" eyebrow="Affiliated organizations" title="Founder-Led Organizations">
          <ul className="ogrid">{affiliated.map((p) => <PartnerCard key={p.id} p={p} />)}</ul>
          <p className="onote">These organizations are founded or led by Frantz Coutard. They are listed for transparency and are not independent third-party endorsements.</p>
        </Section>
      )}

      {impact.length > 0 && (
        <Section id="opt-impact" eyebrow="Community impact" title="Impact, by the Numbers" alt
          intro="Figures from our community programs, with the reporting date and whether each is completed or still planned.">
          <ul className="oimpact">{impact.map((i, k) => <ImpactItem key={k} i={i} />)}</ul>
        </Section>
      )}

      <section className="octa" id="become-a-partner" aria-labelledby="opt-cta-h">
        <div className="owrap octa__in">
          <div>
            <h2 id="opt-cta-h">{cta.title}</h2>
            <p>{cta.text}</p>
          </div>
          <CtaButton label={cta.button_label || 'Explore Partnership Opportunities'} />
        </div>
      </section>
    </main>
  )
}
