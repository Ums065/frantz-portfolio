import { useEffect, useState } from 'react'
import { Link, useLocation } from 'react-router-dom'
import { useSeo } from '../hooks/useSeo'
import { api, type Post } from '../lib/api'
import { PERSON_ID, SITE_ORIGIN } from '../lib/seoIdentity'
import { platforms } from '../lib/platforms'
import { FRANTZ_SIGNATURE } from '../lib/brandAssets'
import PlatformCard from '../components/PlatformCard'

const portrait = '/assets/awards/frantz-coutard.webp'
const beliefs = [
  'Technology should empower people.',
  'Communities should have access to opportunity.',
  'Entrepreneurship should create pathways to economic mobility.',
  'Faith should guide purpose.',
  'Success should be measured by the lives impacted.',
]

interface Milestone {
  year: string
  title: string
  copy: string
  /* Internal cross-links to the page that holds the evidence for this milestone. */
  links?: { to: string; label: string }[]
}

const journeyMilestones: Milestone[] = [
  {
    year: '1997',
    title: 'Arrived in the United States',
    copy: 'Frantz immigrated from Haiti with no English and a deep belief that faith, discipline, and persistence could create a better future.',
  },
  {
    year: 'June 2018',
    title: 'Fatherhood reshaped the mission',
    copy: 'The birth of Julia L\'Or Coutard deepened his purpose, strengthened his focus on legacy, and made him even more committed to building for the next generation.',
  },
  {
    year: 'November 2018',
    title: 'TrendCatch Digital Advertising launches',
    copy: 'He started with a clear problem to solve: local businesses needed affordable visibility inside the communities they served.',
  },
  {
    /* Developer handoff 2026-12-04, Fix A. Participation is personally confirmed by Frantz;
       the recording itself has not been independently reviewed. */
    year: 'November 2020',
    title: 'Radio Télé Solidarité entrepreneurship panel',
    copy: 'Frantz participated in a Radio Télé Solidarité panel discussion on Haitian entrepreneurship, business development and the Haitian business community in New York.',
    links: [
      { to: '/references#radio-tele-solidarite-2020', label: 'Read the original listing' },
      { to: '/media', label: 'See it in the Media Center' },
    ],
  },
  {
    /* Developer handoff 2026-12-04, Fix B. Do not imply the citation was awarded for the
       presidency: that is not established, and the tenure dates are not confirmed. */
    year: 'March 2024',
    title: 'Nassau County Legislature Citation',
    copy: 'At the Gift of Writing Foundation’s 11th Annual Fundraising Gala at Westbury Manor, Frantz received a Nassau County Legislature Citation, presented by Legislators Carrié Solages and Siela A. Bynoe. He previously served as President of the Gift of Writing Foundation.',
    links: [{ to: '/awards', label: 'See it on Awards & Recognition' }],
  },
  {
    year: 'January 2026',
    title: 'TrendCatch Network is born',
    copy: 'After years of learning and development, the vision expanded into a broader ecosystem built around commerce, connection, and community impact.',
  },
]

export default function About() {
  const [posts, setPosts] = useState<Post[]>([])
  const { hash } = useLocation()

  useSeo({
    title: 'About',
    description: 'Faith, family, and purpose - the story of Frantz Coutard, award-winning entrepreneur, technology innovator, and community advocate.',
    image: '/assets/awards/frantz-coutard.webp',
    imageAlt: 'Frantz Coutard, Founder & CEO of Trend Catch Network Inc.',
    /* /about is the one page that is primarily about the person, so it is the one
       page that gets ProfilePage. mainEntity points at the Person node in
       index.html by @id rather than describing him again. */
    jsonLd: {
      '@context': 'https://schema.org',
      '@type': 'ProfilePage',
      '@id': `${SITE_ORIGIN}/about#profilepage`,
      url: `${SITE_ORIGIN}/about`,
      name: 'About Frantz Coutard',
      mainEntity: { '@id': PERSON_ID },
    },
  })

  useEffect(() => {
    window.scrollTo(0, 0)
    // Deep links such as /about#milestones (from the Awards page) land on that section.
    if (hash) {
      const t = window.setTimeout(() => document.getElementById(hash.slice(1))?.scrollIntoView({ behavior: 'smooth', block: 'start' }), 400)
      return () => window.clearTimeout(t)
    }
  }, [hash])

  // The author bio links to what he has written: every article is reachable from here.
  useEffect(() => {
    api.get<{ posts: Post[] }>('posts')
      .then((d) => setPosts(Array.isArray(d.posts) ? d.posts.slice(0, 8) : []))
      .catch(() => setPosts([]))
  }, [])

  return (
    <main className="page about-page">
      {/* ---------- Hero ---------- */}
      <section className="page-hero">
        <div className="wrap page-hero__grid">
          <div className="page-hero__photo reveal in">
            <img src={portrait} alt="Frantz Coutard" loading="eager" decoding="async" />
          </div>
          <div className="page-hero__copy">
            <div className="eyebrow reveal in">About Frantz Coutard</div>
            <h1 className="page-hero__title gold-text reveal in">Faith. Family.<br />Purpose.</h1>
            <div className="page-hero__roles reveal in d1">
              <span>CEO &amp; Founder, TrendCatch Network</span><span className="dot">&bull;</span>
              <span>Founder &amp; President, TrendCatch Gives Back Inc.</span>
            </div>
            <p className="page-hero__lead reveal in d1">
              Award-winning entrepreneur, technology innovator, and community advocate building
              platforms that strengthen communities, expand opportunity, and improve lives.
            </p>
            <div className="page-hero__chips reveal in d2">
              <span className="chip">Award-Winning Entrepreneur</span>
              <span className="chip">Technology Innovator</span>
              <span className="chip">Community Advocate</span>
            </div>
          </div>
        </div>
      </section>

      <div className="wrap"><div className="sec-divider" /></div>

      {/* ---------- Faith, Family & Purpose ---------- */}
      <section className="block">
        <div className="wrap">
          <div className="legacy-grid">
            <div className="legacy__photo legacy__photo--square reveal">
              <img src="/assets/Frantz.webp" alt="Frantz Coutard portrait" loading="lazy" decoding="async" />
            </div>
            <div className="legacy">
              <div className="eyebrow reveal">Faith, Family &amp; Purpose</div>
              <h2 className="reveal gold-text" style={{ marginTop: 14 }}>
                A Man of Faith<span className="l2">First</span>
              </h2>
              <p className="reveal d1">
                Above all else, Frantz Coutard is a man of faith. As a practicing Catholic, he believes every opportunity, accomplishment, challenge, and blessing in his life has been made possible through God&apos;s grace and guidance.
              </p>
              <p className="reveal d1">
                He is a devoted husband and proud father. In June 2018, Frantz welcomed his first and only child, Julia L&apos;Or Coutard - a moment that transformed his perspective and deepened his commitment to building systems and opportunities for future generations. Today he proudly embraces the role of a Girl Dad.
              </p>
              <p className="reveal d2" style={{ color: '#ece6d8', fontFamily: 'var(--f-serif)', fontSize: 18 }}>
                Success is not simply about building wealth - it is about creating opportunities, empowering people, and leaving behind something greater than oneself.
              </p>
            </div>
          </div>
        </div>
      </section>

      <div className="wrap"><div className="sec-divider" /></div>

      {/* ---------- The Entrepreneurial Journey ---------- */}
      <section className="block block--alt">
        <div className="wrap">
          <div className="block__head reveal">
            <div className="section-title"><span className="ln l" /><h2 className="gold-text">The Entrepreneurial Journey</h2><span className="ln r" /></div>
            <p className="sub">From Haiti to building an ecosystem for communities.</p>
          </div>
          <div className="prose reveal">
            <p>Born in Haiti and immigrating to the United States in 1997, Frantz arrived without speaking English and experienced firsthand the challenges immigrant and underserved families face. Through perseverance, determination, and faith, he developed a passion for entrepreneurship, technology, community development, and innovation.</p>
            <p>In November 2018, Frantz launched <b>TrendCatch Digital Advertising</b> with a simple but powerful mission: to help local businesses gain affordable visibility within their own communities. What began as a digital advertising company quickly evolved into something much larger.</p>
            <p>Over the next several years, he studied consumer behavior, local commerce, retail ecosystems, community engagement, technology infrastructure, and the challenges facing small businesses. Through that journey, he recognized that local communities needed far more than advertising. They needed an ecosystem. They needed technology. They needed connection. They needed opportunity.</p>
            <p>In <b>January 2026</b>, after more than six years of development, learning, and community engagement, <b>TrendCatch Network</b> was officially born.</p>
          </div>
        </div>
      </section>

      <div className="wrap"><div className="sec-divider" /></div>

      {/* ---------- Milestones ---------- */}
      <section className="block" id="milestones">
        <div className="wrap">
          <div className="block__head reveal">
            <div className="section-title"><span className="ln l" /><h2 className="gold-text">Key Milestones</h2><span className="ln r" /></div>
            <p className="sub">A short timeline that connects the personal story to the public mission.</p>
          </div>
          <div className="about-timeline">
            {journeyMilestones.map((item, index) => (
              <article className={`glass about-timeline__card reveal d${(index % 3) + 1}`} key={item.year + item.title}>
                <span className="about-timeline__year">{item.year}</span>
                <h3>{item.title}</h3>
                <p>{item.copy}</p>
                {item.links?.map((l) => (
                  <p key={l.to}><Link to={l.to}>{l.label}</Link></p>
                ))}
              </article>
            ))}
          </div>
        </div>
      </section>

      <div className="wrap"><div className="sec-divider" /></div>

      {/* ---------- Writing + evidence: real links to articles, awards and press ---------- */}
      {posts.length > 0 && (
        <>
          <section className="block block--alt">
            <div className="wrap">
              <div className="block__head reveal">
                <div className="section-title"><span className="ln l" /><h2 className="gold-text">Writing &amp; Insights</h2><span className="ln r" /></div>
                <p className="sub">Articles by Frantz on technology, local commerce, entrepreneurship, and community impact.</p>
              </div>
              <ul className="prose reveal" style={{ listStyle: 'none', padding: 0, display: 'grid', gap: 10 }}>
                {posts.map((p) => (
                  <li key={p.id}><Link to={`/blog/${p.id}`}>{p.title}</Link></li>
                ))}
              </ul>
              <div className="reveal d1 about-cta">
                <Link className="btn btn--solid" to="/blog">Read All Articles</Link>
                <Link className="btn" to="/media">Press &amp; Media Center</Link>
              </div>
            </div>
          </section>
          <div className="wrap"><div className="sec-divider" /></div>
        </>
      )}

      {/* ---------- Platforms ---------- */}
      <section className="block">
        <div className="wrap">
          <div className="block__head reveal">
            <div className="section-title"><span className="ln l" /><h2 className="gold-text">WHAT'S IN DEVELOPMENT</h2><span className="ln r" /></div>
            <p className="sub">Innovative platforms and organizations currently being built to shape the future of local commerce and community engagement.</p>
          </div>
          <div className="platform-grid">
            {platforms.map((p, i) => (
              <PlatformCard key={p.name} platform={p} delay={(i % 3) + 1} />
            ))}
          </div>
        </div>
      </section>

      <div className="wrap"><div className="sec-divider" /></div>

      {/* ---------- Legacy / beliefs ---------- */}
      <section className="block block--alt">
        <div className="wrap">
          <div className="block__head reveal">
            <div className="section-title"><span className="ln l" /><h2 className="gold-text">THE VISION</h2><span className="ln r" /></div>
          </div>
          <div className="beliefs reveal">
            {beliefs.map((b) => (
              <div className="belief" key={b}>
                <span className="belief__star"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 3l2.5 6.2 6.7.5-5.1 4.3 1.6 6.5L12 17.6 6.3 20.5l1.6-6.5-5.1-4.3 6.7-.5z" /></svg></span>
                <span>{b}</span>
              </div>
            ))}
          </div>
          <p className="legacy-close reveal d1">
            Through TrendCatch Network, TrendCatch Player Technology, Unlock A Cause, TrendCatch EDU, ShelfLink, and TrendCatch Gives Back Inc., Frantz is building technology platforms that strengthen communities, support economic growth, create opportunities, and improve lives. Guided by God, inspired by family, and committed to service - his mission is to leave behind something greater than himself.
          </p>
          <img className="sig-line signature-mark reveal d1" src={FRANTZ_SIGNATURE} alt="Frantz Coutard signature" loading="lazy" decoding="async" style={{ width: 'min(100%, 220px)', margin: '8px auto 24px' }} />
          <div className="reveal d2 about-cta">
            <Link className="btn btn--solid" to="/awards">View Awards &amp; Recognition</Link>
            <a className="btn" href="https://www.nysenate.gov/legislation/bills/2025/K998" target="_blank" rel="noopener noreferrer">NY State Assembly Resolution K998 (official record)</a>
            <Link className="btn" to="/photos">Official Photo Gallery</Link>
            <Link className="btn" to="/#speaking">Book Frantz to Speak</Link>
          </div>
        </div>
      </section>
    </main>
  )
}
