import { useEffect, useState, type ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { api, type PartnersPayload, type PartnerRow, type PartnerPage, type PartnerImpact } from '../lib/api'
import { useSeo } from '../hooks/useSeo'
import { PERSON_REF, SITE_ORIGIN } from '../lib/seoIdentity'

/* /partner — "Partnerships & Strategic Collaborations".
   Only records the owner has approved reach this page (the API filters them), and every
   section hides itself when it has nothing approved to show: no placeholders, no counters
   without a source, no prospective partners. Dark hero, white headline, green accent. */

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
.opartners{background:#0a0d0b;color:#e6ebe7;font-family:var(--f-body,Inter,system-ui,sans-serif);}
.opartners .owrap{max-width:1160px;margin:0 auto;padding:0 24px;}
.opartners h1,.opartners h2,.opartners h3{font-family:var(--f-serif,"Playfair Display",Georgia,serif);}
.opartners .oeyebrow{font-size:12px;font-weight:700;letter-spacing:.2em;text-transform:uppercase;color:#4fd08a;}
.opartners .obtn{display:inline-flex;align-items:center;gap:8px;border-radius:10px;padding:14px 26px;font-weight:700;font-size:14px;letter-spacing:.03em;text-decoration:none;cursor:pointer;border:0;transition:transform .2s,box-shadow .2s,background .2s;}
.opartners .obtn--green{background:#1f9d62;color:#fff;box-shadow:0 8px 22px rgba(31,157,98,.3);}
.opartners .obtn--green:hover{background:#26b472;transform:translateY(-2px);}
.opartners a:focus-visible,.opartners .obtn:focus-visible{outline:3px solid #8fe0b6;outline-offset:3px;border-radius:6px;}
/* hero */
.opartners .ohero{position:relative;overflow:hidden;background:radial-gradient(900px 420px at 80% -10%,rgba(31,157,98,.22),transparent 70%),linear-gradient(160deg,#0d1612,#0a0d0b);border-bottom:1px solid rgba(79,208,138,.22);}
.opartners .ohero__bg{position:absolute;inset:0;background-size:cover;background-position:center;opacity:.22;}
.opartners .ohero__in{position:relative;padding:96px 0 88px;max-width:820px;}
.opartners .ohero__headline{color:#fff;font-family:var(--f-serif,Georgia,serif);font-weight:700;font-size:clamp(36px,6vw,66px);line-height:1.06;margin:16px 0 0;}
.opartners .ohero__rule{width:72px;height:4px;border-radius:2px;background:linear-gradient(90deg,#1f9d62,#4fd08a);margin:26px 0;}
.opartners .ohero__sub{color:#c3cdc6;font-size:18px;line-height:1.7;max-width:620px;margin:0 0 30px;}
/* intro */
.opartners .osection{padding:64px 0;}
.opartners .osection--alt{background:#0d1210;border-top:1px solid rgba(79,208,138,.12);border-bottom:1px solid rgba(79,208,138,.12);}
.opartners .ointro{max-width:800px;}
.opartners .ointro h1{color:#fff;font-size:clamp(28px,4.4vw,44px);line-height:1.15;margin:12px 0 22px;}
.opartners .ointro p{color:#c3cdc6;font-size:16.5px;line-height:1.8;margin:0 0 18px;}
.opartners .oquote{margin:30px 0 0;padding:6px 0 6px 22px;border-left:4px solid #1f9d62;}
.opartners .oquote p{color:#fff;font-family:var(--f-serif,Georgia,serif);font-size:clamp(19px,2.6vw,24px);line-height:1.5;font-style:italic;margin:0 0 8px;}
.opartners .oquote cite{color:#4fd08a;font-style:normal;font-weight:700;font-size:14px;}
/* section heads */
.opartners .ohead{margin-bottom:26px;max-width:760px;}
.opartners .ohead h2{color:#fff;font-size:clamp(24px,3.4vw,34px);margin:8px 0 8px;}
.opartners .ohead p{color:#9fb0a5;font-size:14.5px;line-height:1.65;margin:0;}
/* cards */
.opartners .ogrid{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:18px;list-style:none;margin:0;padding:0;}
.opartners .ogrid--feat{grid-template-columns:repeat(auto-fill,minmax(320px,1fr));}
.opartners .ocard{background:rgba(255,255,255,.035);border:1px solid rgba(79,208,138,.2);border-radius:14px;padding:22px;display:flex;flex-direction:column;gap:8px;height:100%;}
.opartners .ocard--feat{border-color:rgba(79,208,138,.4);background:linear-gradient(160deg,rgba(31,157,98,.1),rgba(255,255,255,.02));}
.opartners .ocard__logo{height:72px;display:flex;align-items:center;margin-bottom:6px;}
.opartners .ocard__logo img{max-height:72px;max-width:180px;width:auto;height:auto;object-fit:contain;background:#fff;border-radius:8px;padding:6px;}
.opartners .ocard__role{align-self:flex-start;font-size:11px;font-weight:800;letter-spacing:.07em;text-transform:uppercase;color:#4fd08a;background:rgba(79,208,138,.12);border:1px solid rgba(79,208,138,.3);border-radius:999px;padding:4px 11px;}
.opartners .ocard__name{color:#fff;font-weight:800;font-size:18px;line-height:1.25;margin:0;font-family:var(--f-body,Inter,system-ui,sans-serif);}
.opartners .ocard__name a{color:inherit;text-decoration:none;border-bottom:1px solid rgba(79,208,138,.5);}
.opartners .ocard__name a:hover{color:#8fe0b6;}
.opartners .ocard__init{color:#c3cdc6;font-size:14px;line-height:1.55;margin:0;}
.opartners .ocard__meta{display:flex;flex-wrap:wrap;gap:8px;margin-top:auto;padding-top:10px;color:#8fa296;font-size:12.5px;}
.opartners .obadge{font-size:11px;font-weight:700;letter-spacing:.05em;text-transform:uppercase;border-radius:6px;padding:3px 8px;border:1px solid rgba(255,255,255,.18);color:#c3cdc6;}
.opartners .obadge--planned{border-color:rgba(240,196,80,.5);color:#f0c450;}
.opartners .obadge--completed{border-color:rgba(79,208,138,.5);color:#4fd08a;}
.opartners .onote{color:#8fa296;font-size:13px;line-height:1.6;margin:22px 0 0;max-width:760px;}
.opartners .osr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;}
/* impact */
.opartners .oimpact{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:16px;list-style:none;margin:0;padding:0;}
.opartners .oimpact li{background:rgba(255,255,255,.035);border:1px solid rgba(79,208,138,.22);border-radius:14px;padding:22px 20px;}
.opartners .oimpact__val{color:#fff;font-family:var(--f-serif,Georgia,serif);font-size:clamp(30px,4vw,40px);line-height:1.05;}
.opartners .oimpact__lbl{color:#c3cdc6;font-size:14px;margin:8px 0 10px;line-height:1.4;}
/* CTA */
.opartners .octa{background:linear-gradient(160deg,#0f1c15,#0a0d0b);border-top:1px solid rgba(79,208,138,.25);}
.opartners .octa__in{display:flex;align-items:center;justify-content:space-between;gap:28px;flex-wrap:wrap;padding-top:56px;padding-bottom:56px;}
.opartners .octa h2{color:#fff;font-size:clamp(24px,3.4vw,32px);margin:0 0 10px;}
.opartners .octa p{color:#c3cdc6;font-size:15.5px;line-height:1.7;max-width:640px;margin:0;}
@media(max-width:700px){
  .opartners .owrap{padding:0 18px;}
  .opartners .ohero__in{padding:96px 0 58px;}
  .opartners .ohero__sub{font-size:16px;}
  .opartners .osection{padding:46px 0;}
  .opartners .ogrid,.opartners .ogrid--feat{grid-template-columns:1fr;}
  .opartners .obtn{width:100%;justify-content:center;}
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

function PartnerCard({ p, feat }: { p: PartnerRow; feat?: boolean }) {
  const year = yearLabel(p)
  return (
    <li>
      <article className={`ocard${feat ? ' ocard--feat' : ''}`}>
        {p.logo_url && (
          <div className="ocard__logo">
            <img src={p.logo_url} alt={`${p.name} logo`} width={180} height={72} loading="lazy" decoding="async" />
          </div>
        )}
        {p.partner_type && <span className="ocard__role">{p.partner_type}</span>}
        <h3 className="ocard__name">{p.website ? <ExtLink href={p.website}>{p.name}</ExtLink> : p.name}</h3>
        {p.initiative && <p className="ocard__init">{p.initiative}</p>}
        {p.blurb && <p className="ocard__init">{p.blurb}</p>}
        {(!!year || !!p.initiative_status || !!p.is_historical) && (
          <div className="ocard__meta">
            {year && <span>{year}</span>}
            {p.initiative_status && <span className={`obadge obadge--${p.initiative_status}`}>{p.initiative_status === 'planned' ? 'Planned' : 'Completed'}</span>}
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
    ? <Link className="obtn obtn--green" to={ctaLink}>{label} →</Link>
    : <a className="obtn obtn--green" href={ctaLink} target="_blank" rel="noopener noreferrer">{label} →</a>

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
