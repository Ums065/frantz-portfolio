import { useEffect, useRef, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { api, type PostDetail } from '../lib/api'
import { isSavedItem, toggleSavedItem } from '../lib/memberStorage'
import { useSeo } from '../hooks/useSeo'
import { GoodRead, ReadingProgress, ReadingTime, ShareButton, useGoodRead, useReadTracking, visitorId } from '../components/ArticleEngagement'
import RichText from '../components/RichText'
import { PERSON_REF, SITE_ORIGIN } from '../lib/seoIdentity'

const cover = '/assets/abstract-gold-network.webp'
/** A one-line summary of the body for an article with no excerpt - same idea as fc_text_snippet() in spa.php. */
const snippet = (body: string, max = 155) => {
  const t = (body || '').replace(/\[([^\]\n]{1,160})\]\(\s*[^\s)]{1,500}\s*\)/g, '$1').replace(/\s+/g, ' ').trim()
  if (t.length <= max) return t
  const cut = t.slice(0, max)
  const sp = cut.lastIndexOf(' ')
  return (sp > max * 0.6 ? cut.slice(0, sp) : cut).replace(/[ ,;:-]+$/, '') + '…'
}
/** Structured data wants an absolute image address; uploads are stored as "/api/uploads/...". */
const absoluteUrl = (p: string) => (/^https?:\/\//i.test(p) ? p : SITE_ORIGIN + (p.startsWith('/') ? p : `/${p}`))
const fmt = (d: string) => new Date(d + 'T00:00:00').toLocaleString('en-US', { month: 'long', day: 'numeric', year: 'numeric' })

export default function BlogPost() {
  const { id } = useParams<{ id: string }>()
  const [post, setPost] = useState<PostDetail | null>(null)
  const [notFound, setNotFound] = useState(false)
  const [saved, setSaved] = useState(false)

  useSeo({
    title: post?.title || 'Article',
    description: post?.excerpt || (post ? snippet(post.body) : '') || undefined,
    image: post ? (post.cover_image || cover) : undefined,
    type: 'article',
    publishedTime: post?.published_at || undefined,
    /* BlogPosting, not Article, and the same shape spa.php writes into the served
       HTML. Both used to be on the page at once - a server BlogPosting plus this
       client Article - which is the "duplicate Article markup" in the SEO audit.
       Now there is one: this replaces the server's block (both carry
       data-seo="page") and describes the same post. The author points at the one
       Person node in index.html by @id. */
    jsonLd: post ? {
      '@context': 'https://schema.org',
      '@type': 'BlogPosting',
      headline: post.title,
      description: post.excerpt || snippet(post.body) || undefined,
      image: absoluteUrl(post.cover_image || cover),
      datePublished: post.published_at || undefined,
      dateModified: (post.updated_at || post.published_at || '').slice(0, 10) || undefined,
      articleSection: post.category || undefined,
      author: PERSON_REF,
      publisher: {
        '@type': 'Organization',
        name: 'Frantz Coutard',
        logo: { '@type': 'ImageObject', url: 'https://frantzcoutard.com/assets/fc-logo.webp' },
      },
      mainEntityOfPage: { '@type': 'WebPage', '@id': `https://frantzcoutard.com/blog/${post.id}` },
    } : undefined,
  })

  useEffect(() => {
    window.scrollTo(0, 0)
    setPost(null)
    setNotFound(false)
    setSaved(false)
    // The visitor id lets the server say whether THIS reader already liked it.
    api.get<{ post: PostDetail }>(`posts/${id}?v=${encodeURIComponent(visitorId())}`)
      .then((d) => {
        setPost(d.post)
        setSaved(isSavedItem('article', String(d.post.id)))
      })
      .catch(() => setNotFound(true))
  }, [id])
  const bodyRef = useRef<HTMLDivElement | null>(null)
  useReadTracking(post?.id, bodyRef)
  // One like state for the whole article - the button appears twice.
  const good = useGoodRead(post?.id, post?.engagement)

  const toggle = () => {
    if (!post) return
    const next = toggleSavedItem('article', {
      id: String(post.id),
      title: post.title,
      href: `/blog/${post.id}`,
      meta: `${post.category} · ${fmt(post.published_at)}`,
    })
    setSaved(next.some((item) => item.id === String(post.id)))
    window.fcToast?.(next.some((item) => item.id === String(post.id)) ? 'Saved for later.' : 'Removed from saved articles.')
  }

  return (
    <main className="page">
      {post && <ReadingProgress />}
      <section className="block" style={{ paddingTop: 40 }}>
        <div className="wrap">
          <article className="post-article">
            <Link className="post-back" to="/blog">
              <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" strokeWidth={2}><path d="M19 12H5M11 6l-6 6 6 6" /></svg>
              All Articles
            </Link>

            {notFound && <p style={{ color: 'var(--muted)' }}>Article not found. <Link to="/blog" style={{ color: 'var(--gold-light)' }}>Back to the blog</Link>.</p>}

            {post && (
              <>
                <div className="kicker" style={{ marginBottom: 10 }}>
                  <span className="cat">{post.category}</span><span>&bull;</span><span>{fmt(post.published_at)}</span>
                  <span>&bull;</span><ReadingTime text={post.body || post.excerpt} />
                </div>
                <h1 className="gold-text">{post.title}</h1>
                {/* Like and Share sit together, once, above the article. */}
                <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap', margin: '0 0 22px', alignItems: 'center' }}>
                  <GoodRead state={good} />
                  <ShareButton title={post.title} url={`${window.location.origin}/blog/${post.id}`} postId={post.id} />
                  <button className={saved ? 'btn btn--sm btn--solid' : 'btn btn--sm'} type="button" onClick={toggle}>
                    {saved ? 'Saved' : 'Save Article'}
                  </button>
                  <button className="btn btn--sm" type="button" data-request="Newsletter Topic">
                    Request Update
                  </button>
                </div>
                {/* contain, not cover: the whole picture, never a cropped one. */}
                <div className="post-cover">
                  <img src={post.cover_image || cover} alt={post.title ? `Cover image for the article: ${post.title}` : 'Article cover'} loading="eager" decoding="async" />
                </div>
                <div className="post-article__body" ref={bodyRef}>
                  <RichText text={post.body || post.excerpt} />
                </div>
                {/* Asked for again at the end, where someone who actually read it is. */}
                <div className="post-endbar">
                  <GoodRead state={good} />
                  <ShareButton title={post.title} url={`${window.location.origin}/blog/${post.id}`} postId={post.id} align="right" />
                </div>

                {/* Somewhere to go next, rather than a dead end at the bottom. */}
                {(post.related || []).length > 0 && (
                  <section className="post-related">
                    <h2>Keep reading</h2>
                    <div className="post-related__grid">
                      {(post.related || []).map((r) => (
                        <Link className="post-related__card" to={`/blog/${r.id}`} key={r.id}>
                          <span className="post-related__img">
                            <img src={r.cover_image || cover} alt="" loading="lazy" decoding="async" />
                          </span>
                          <span className="post-related__cat">{r.category}</span>
                          <span className="post-related__title">{r.title}</span>
                        </Link>
                      ))}
                    </div>
                  </section>
                )}
              </>
            )}
          </article>
        </div>
      </section>
    </main>
  )
}
