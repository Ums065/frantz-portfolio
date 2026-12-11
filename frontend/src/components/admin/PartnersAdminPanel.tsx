import { useEffect, useMemo, useState } from 'react'
import { api, type PartnerRow, type PartnerPage, type PartnerImpact, type PartnerCategory, type PartnerEvent } from '../../lib/api'
import { EcoTable, EcoStatChips } from './EcosystemAdminPanel'

interface EcoAcct { user_id: number; role: string; org_name: string; email: string; approval_status: string; public_listed?: number; has_logo?: boolean; logo_url?: string | null; public_type?: string | null; public_featured?: number }

const TYPE_OPTIONS = ['Founding Partner', 'Presenting Sponsor', 'Corporate Partner', 'Business Partner', 'Media Partner', 'Government Partner', 'School Partner', 'Venue Partner', 'Civic Partner', 'Nonprofit Partner', 'Technology Partner', 'Financial Partner', 'Community Partner']
/* Where a record appears on the public /partner page (internal = never public). */
const CATEGORIES: { value: PartnerCategory; label: string }[] = [
  { value: 'featured', label: 'Featured relationship (sponsor / event host)' },
  { value: 'community', label: 'Community partner' },
  { value: 'technology', label: 'Technology client / collaboration' },
  { value: 'affiliated', label: 'Affiliated organization (founder-led)' },
  { value: 'internal', label: 'Internal reference only (never public)' },
]
const catLabel = (c?: string) => CATEGORIES.find((x) => x.value === c)?.label.split(' (')[0] || 'Community partner'
/* Short names for table cells and filters. */
const CAT_SHORT: Record<string, string> = { featured: 'Featured', community: 'Community', technology: 'Technology', affiliated: 'Affiliated', internal: 'Internal' }
const catShort = (c?: string) => CAT_SHORT[c || 'community'] || 'Community'
const DESIGNATIONS = ['Corporate & Community Impact Sponsor', 'Community Event Host', 'Community Distribution Partner', 'Local Business & Community Partner', 'Educational Technology Collaboration', 'Retail Technology Client', 'Digital Signage Client', 'Technology Client', 'Affiliated nonprofit']

const inp: React.CSSProperties = { padding: '9px 11px', borderRadius: 8, border: '1px solid var(--line)', background: 'rgba(255,255,255,0.04)', color: 'var(--ivory)', fontSize: 13, width: '100%', minWidth: 0, fontFamily: 'inherit' }
const lbl: React.CSSProperties = { display: 'grid', gap: 4, fontSize: 11, fontWeight: 600, letterSpacing: '.04em', textTransform: 'uppercase', color: 'var(--muted)', minWidth: 0 }
const optStyle = { background: '#181509', color: 'var(--ivory)' }
const danger: React.CSSProperties = { color: '#e08a8a', borderColor: '#e08a8a' }
const grid = (min: number): React.CSSProperties => ({ display: 'grid', gap: 12, gridTemplateColumns: `repeat(auto-fit,minmax(min(${min}px,100%),1fr))` })

const emptyPartner = (): Partial<PartnerRow> => ({ name: '', logo_url: '', category: 'community', partner_type: '', events: [], affiliated_entity: '', partner_since: '', end_date: '', website: '', blurb: '', internal_notes: '', approval_status: 'pending', is_featured: 0, is_media_partner: 0, status: 'published', sort_order: 0 })

type Sub = 'records' | 'logos' | 'content'

export default function PartnersAdminPanel() {
  const [sub, setSub] = useState<Sub>('records')
  const [rows, setRows] = useState<PartnerRow[]>([])
  const [loaded, setLoaded] = useState(false)
  const [editing, setEditing] = useState<Partial<PartnerRow> | null>(null)
  const [busy, setBusy] = useState(false); const [err, setErr] = useState('')
  const [page, setPage] = useState<PartnerPage | null>(null)
  const [pageBusy, setPageBusy] = useState(false); const [pageMsg, setPageMsg] = useState('')
  // Live partner/sponsor accounts (from their dashboards) awaiting logo publication.
  const [ecoAccts, setEcoAccts] = useState<EcoAcct[]>([])
  const [preview, setPreview] = useState<string | null>(null)
  const toast = (m: string) => window.fcToast?.(m)

  const loadEco = () => api.get<{ accounts: EcoAcct[] }>('admin/ecosystem/accounts')
    .then((d) => setEcoAccts(d.accounts || [])).catch(() => {})
  const load = () => {
    api.get<{ partners: PartnerRow[] }>('admin/partners').then((d) => setRows(d.partners || [])).catch(() => {}).finally(() => setLoaded(true))
    api.get<{ page: PartnerPage }>('admin/partners/settings').then((d) => setPage(d.page)).catch(() => {})
    loadEco()
  }
  useEffect(() => { load() }, [])
  useEffect(() => {
    if (!editing && !preview) return
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') { setEditing(null); setPreview(null) } }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [editing, preview])

  /* ---------------- derived counts ---------------- */
  const approvedCount = rows.filter((r) => r.approval_status === 'approved' && r.category !== 'internal').length
  const awaitingCount = rows.filter((r) => r.category !== 'internal' && r.approval_status !== 'approved' && r.status === 'published').length
  const internalCount = rows.filter((r) => r.category === 'internal').length
  const draftCount = rows.filter((r) => r.status === 'draft').length
  const pendingLogos = useMemo(() => ecoAccts.filter((a) => ['partner', 'sponsor'].includes(a.role) && a.approval_status === 'approved' && a.has_logo && !a.public_listed), [ecoAccts])
  const publishedLogos = useMemo(() => ecoAccts.filter((a) => ['partner', 'sponsor'].includes(a.role) && a.public_listed), [ecoAccts])

  /* ---------------- records actions ---------------- */
  const setApproval = async (r: PartnerRow, approved: boolean) => {
    try { await api.put(`admin/partner/${r.id}/approval`, { approved }); load() }
    catch (e) { toast(e instanceof Error ? e.message : 'Could not change approval.') }
  }
  const bulk = async (action: 'approve' | 'pending' | 'delete', ids: number[]) => {
    const n = ids.length
    if (action === 'approve' && !window.confirm(`Approve ${n} record${n === 1 ? '' : 's'} for the public Partners page? Only do this once the names, roles, dates and logo permissions are confirmed.`)) return
    if (action === 'delete' && !window.confirm(`Delete ${n} record${n === 1 ? '' : 's'}? This cannot be undone.`)) return
    try { const d = await api.post<{ message: string }>('admin/partners/bulk', { ids, action }); toast(d.message); load() }
    catch (e) { toast(e instanceof Error ? e.message : 'Bulk action failed.') }
  }
  const remove = async (r: PartnerRow) => {
    if (!window.confirm(`Delete "${r.name}"? This cannot be undone.`)) return
    try { await api.del(`admin/partner/${r.id}`); load() } catch { toast('Could not delete.') }
  }
  const set = (patch: Partial<PartnerRow>) => setEditing((e) => ({ ...(e || {}), ...patch }))
  /* Events a sponsor took part in: one card, many events. */
  const events = editing?.events || []
  const setEvent = (i: number, patch: Partial<PartnerEvent>) => set({ events: events.map((ev, j) => (j === i ? { ...ev, ...patch } : ev)) })
  const addEvent = () => set({ events: [...events, { title: '', event_date: null, role: null, status: 'completed' }] })
  const removeEvent = (i: number) => set({ events: events.filter((_, j) => j !== i) })
  const save = async () => {
    if (!editing) return
    setErr('')
    if (!String(editing.name || '').trim()) { setErr('Name is required.'); return }
    setBusy(true)
    try {
      if (editing.id) await api.put(`admin/partner/${editing.id}`, editing)
      else await api.post('admin/partner', editing)
      toast('Saved.'); setEditing(null); load()
    } catch (e) { setErr(e instanceof Error ? e.message : 'Could not save the record.') } finally { setBusy(false) }
  }
  const uploadLogo = async (file: File | null) => {
    if (!file) return
    setBusy(true)
    try { const d = await api.upload<{ url: string }>('admin/upload', file); set({ logo_url: d.url }) }
    catch (e) { setErr(e instanceof Error ? e.message : 'Logo upload failed.') } finally { setBusy(false) }
  }

  /* ---------------- dashboard-logo actions ---------------- */
  const defaultType = (a: EcoAcct) => a.public_type || (a.role === 'sponsor' ? 'Presenting Sponsor' : 'Business Partner')
  const setMeta = async (id: number, patch: { partner_type?: string; featured?: boolean }) => {
    setEcoAccts((list) => list.map((a) => a.user_id === id ? { ...a, ...(patch.partner_type !== undefined ? { public_type: patch.partner_type } : {}), ...(patch.featured !== undefined ? { public_featured: patch.featured ? 1 : 0 } : {}) } : a))
    try { await api.put(`admin/ecosystem/account/${id}/public-meta`, patch) }
    catch (e) { toast(e instanceof Error ? e.message : 'Could not save, please retry.'); await loadEco() }
  }
  const rejectLogo = async (a: EcoAcct) => {
    const note = window.prompt(`Reject ${a.org_name}'s logo? Optionally add a reason for them (e.g. "use a square, transparent PNG"):`, '')
    if (note === null) return
    try { await api.put(`admin/ecosystem/account/${a.user_id}/logo-reject`, { note }); await loadEco() }
    catch (e) { toast(e instanceof Error ? e.message : 'Could not reject the logo.') }
  }
  const publishIds = async (ids: number[]) => {
    if (!ids.length) return
    if (!window.confirm(`Publish ${ids.length} partner logo${ids.length === 1 ? '' : 's'} to the public Partners page? They become visible immediately.`)) return
    let failed = 0
    for (const id of ids) {
      const acct = pendingLogos.find((a) => a.user_id === id)
      try {
        if (acct && !acct.public_type) await api.put(`admin/ecosystem/account/${id}/public-meta`, { partner_type: defaultType(acct) })
        await api.put(`admin/ecosystem/account/${id}/listing`, { listed: true })
      } catch { failed++ }
    }
    await loadEco()
    if (failed) toast(`${failed} could not be published, please retry.`)
  }
  const unpublishOne = async (id: number) => {
    if (!window.confirm('Remove this partner from the public Partners page?')) return
    try { await api.put(`admin/ecosystem/account/${id}/listing`, { listed: false }); await loadEco() } catch { /* ignore */ }
  }

  /* ---------------- page-content actions ---------------- */
  const savePage = async () => {
    if (!page) return
    setPageBusy(true); setPageMsg('')
    try { const d = await api.put<{ page: PartnerPage }>('admin/partners/settings', page); setPage(d.page); setPageMsg('Page content saved.') }
    catch { setPageMsg('Could not save page content.') } finally { setPageBusy(false) }
  }
  const setImpact = (i: number, patch: Partial<PartnerImpact>) => setPage((p) => p ? { ...p, impact: p.impact.map((s, idx) => idx === i ? { ...s, ...patch } : s) } : p)
  const addImpact = () => setPage((p) => p ? { ...p, impact: [...p.impact, { value: '', label: '', status: '', as_of: '', approved: false, internal_note: '' }] } : p)
  const removeImpact = (i: number) => setPage((p) => p ? { ...p, impact: p.impact.filter((_, idx) => idx !== i) } : p)

  const SUBS: Array<{ key: Sub; label: string; badge?: number }> = [
    { key: 'records', label: 'Records', badge: awaitingCount },
    { key: 'logos', label: 'Dashboard logos', badge: pendingLogos.length },
    { key: 'content', label: 'Page content' },
  ]

  return (
    <div style={{ display: 'grid', gap: 14, minWidth: 0 }}>
      <div style={{ background: 'rgba(201,168,76,0.06)', border: '1px solid var(--line)', borderRadius: 12, padding: '13px 16px' }}>
        <div style={{ fontSize: 12, fontWeight: 700, letterSpacing: '.05em', textTransform: 'uppercase', color: 'var(--gold)' }}>What this tab is for</div>
        <p style={{ color: '#d8d3c6', fontSize: 13, lineHeight: 1.6, margin: '5px 0 0' }}>
          Controls the public <strong>/partner</strong> page. <strong>Records</strong>: the organizations and their roles. Nothing is public until it is <strong>Approved</strong>. <strong>Dashboard logos</strong>: sponsor and partner accounts that uploaded a logo. <strong>Page content</strong>: wording and impact figures.
        </p>
      </div>

      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }} role="tablist" aria-label="Partners sections">
        {SUBS.map((t) => (
          <button key={t.key} role="tab" aria-selected={sub === t.key} className={`btn btn--sm${sub === t.key ? ' btn--solid' : ''}`} onClick={() => setSub(t.key)}>
            {t.label}{t.badge ? <span style={{ marginLeft: 7, background: 'var(--gold)', color: '#1a1405', borderRadius: 999, padding: '1px 7px', fontSize: 11, fontWeight: 800 }}>{t.badge}</span> : null}
          </button>
        ))}
      </div>

      {/* ================= RECORDS ================= */}
      {sub === 'records' && (
        <>
          <EcoStatChips items={[
            { label: 'Total', value: rows.length },
            { label: 'Approved', value: approvedCount, tone: 'green', hint: 'Approved and published: visible on the public page.' },
            { label: 'Awaiting approval', value: awaitingCount, tone: 'gold', hint: 'Published but not yet approved: hidden from the public page.' },
            { label: 'Drafts', value: draftCount, tone: 'muted' },
            { label: 'Internal only', value: internalCount, tone: 'blue', hint: 'Never shown publicly.' },
          ]} />
          <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 10, flexWrap: 'wrap' }}>
            <span className="msub" style={{ margin: 0 }}>Confirm the legal name, role, date and logo permission with Frantz before approving.</span>
            <button className="btn btn--solid btn--sm" type="button" onClick={() => { setEditing(emptyPartner()); setErr('') }}>＋ Add record</button>
          </div>
          {!loaded ? <p className="msub">Loading…</p> : (
            <EcoTable<PartnerRow>
              head={['Logo', 'Organization', 'Section', 'Year', 'Approval', 'Status', '']}
              rows={rows}
              pageSize={10}
              searchPlaceholder="Search name, role, event…"
              searchText={(r) => `${r.name} ${r.partner_type || ''} ${(r.events || []).map((e) => `${e.title} ${e.role || ''}`).join(' ')} ${r.affiliated_entity || ''} ${catLabel(r.category)}`}
              filters={[
                { label: 'sections', options: CATEGORIES.map((c) => c.value), valueOf: (r) => r.category || 'community', optLabel: (o) => catShort(o) },
                { label: 'approvals', options: ['approved', 'pending'], valueOf: (r) => r.approval_status || 'pending', optLabel: (o) => (o === 'approved' ? 'Approved' : 'Pending') },
                { label: 'statuses', options: ['published', 'draft'], valueOf: (r) => r.status || 'published', optLabel: (o) => (o === 'published' ? 'Published' : 'Draft') },
              ]}
              rowId={(r) => r.id}
              bulkActions={[
                { label: 'Approve selected', onClick: (ids) => bulk('approve', ids) },
                { label: 'Set to pending', onClick: (ids) => bulk('pending', ids) },
                { label: 'Delete selected', danger: true, onClick: (ids) => bulk('delete', ids) },
              ]}
              renderRow={(r, checkbox) => (
                <tr key={r.id}>{checkbox}
                  <td data-label="Logo">{r.logo_url ? <img src={r.logo_url} alt={`${r.name} logo`} onClick={() => setPreview(r.logo_url || null)} style={{ width: 36, height: 36, objectFit: 'contain', background: '#fff', borderRadius: 6, cursor: 'zoom-in' }} /> : <span className="msub">—</span>}</td>
                  <td data-label="Organization" className="admin-cell--wrap" style={{ minWidth: 200 }}>
                    <div style={{ textAlign: 'inherit' }}>
                      <button type="button" onClick={() => { setEditing({ ...r }); setErr('') }} style={{ background: 'none', border: 0, padding: 0, color: 'var(--ivory)', font: 'inherit', fontWeight: 700, cursor: 'pointer', textAlign: 'inherit' }}>{r.name}</button>
                      {r.partner_type && <div className="msub" style={{ fontSize: 12 }}>{r.partner_type}</div>}
                      {(r.events || []).slice(0, 2).map((ev, i) => <div key={i} className="msub" style={{ fontSize: 12 }}>{ev.title}{ev.status ? ` (${ev.status})` : ''}</div>)}
                      {(r.events || []).length > 2 && <div className="msub" style={{ fontSize: 12 }}>+ {(r.events || []).length - 2} more event{(r.events || []).length - 2 === 1 ? '' : 's'}</div>}
                    </div>
                  </td>
                  <td data-label="Section">{catShort(r.category)}</td>
                  <td data-label="Year">{[r.partner_since, r.end_date].filter(Boolean).join('–') || '—'}</td>
                  <td data-label="Approval">
                    {r.category === 'internal'
                      ? <span className="status-pill status-pill--new">Never public</span>
                      : r.approval_status === 'approved'
                        ? <button className="status-pill status-pill--approved" type="button" title="Click to set back to pending" style={{ cursor: 'pointer' }} onClick={() => void setApproval(r, false)}>Approved ✓</button>
                        : <button className="btn btn--solid btn--sm" type="button" title="Approve: makes this record public" onClick={() => { if (window.confirm(`Approve "${r.name}" for the public Partners page? Confirm the name, role, date and logo permission first.`)) void setApproval(r, true) }}>Approve</button>}
                  </td>
                  <td data-label="Status"><span className={`status-pill ${r.status === 'published' ? 'status-pill--approved' : 'status-pill--new'}`}>{r.status}</span></td>
                  <td>
                    <span style={{ display: 'inline-flex', gap: 6, flexWrap: 'nowrap', justifyContent: 'flex-end' }}>
                      <button className="btn btn--sm" type="button" onClick={() => { setEditing({ ...r }); setErr('') }}>Edit</button>
                      <button className="btn btn--sm" type="button" style={danger} onClick={() => void remove(r)}>Delete</button>
                    </span>
                  </td>
                </tr>
              )}
            />
          )}
        </>
      )}

      {/* ================= DASHBOARD LOGOS ================= */}
      {sub === 'logos' && (
        <>
          <EcoStatChips items={[
            { label: 'Awaiting publication', value: pendingLogos.length, tone: 'gold' },
            { label: 'Published', value: publishedLogos.length, tone: 'green' },
          ]} />
          <div>
            <h3 className="gold-text" style={{ margin: '0 0 4px' }}>Logos awaiting publication</h3>
            <p className="msub" style={{ margin: '0 0 10px' }}>Approved sponsors and partners who uploaded a logo from their dashboard. Select and publish to show them on the public Partners page.</p>
            <EcoTable<EcoAcct>
              head={['Logo', 'Organization', 'Show as', 'Featured', '']}
              rows={pendingLogos}
              pageSize={8}
              searchPlaceholder="Search organization or email…"
              searchText={(a) => `${a.org_name} ${a.email} ${a.role}`}
              filters={[{ label: 'roles', options: ['sponsor', 'partner'], valueOf: (a) => a.role }]}
              rowId={(a) => a.user_id}
              bulkActions={[{ label: 'Publish selected', onClick: (ids) => publishIds(ids) }]}
              renderRow={(a, checkbox) => (
                <tr key={a.user_id}>{checkbox}
                  <td data-label="Logo">{a.logo_url ? <img src={a.logo_url} alt={`${a.org_name} logo`} onClick={() => setPreview(a.logo_url || null)} title="Click to enlarge" style={{ width: 46, height: 46, objectFit: 'contain', background: '#fff', borderRadius: 8, cursor: 'zoom-in' }} /> : <span className="msub">—</span>}</td>
                  <td data-label="Organization" className="admin-cell--wrap"><strong>{a.org_name}</strong><div className="msub" style={{ fontSize: 12, textTransform: 'capitalize' }}>{a.role} · {a.email}</div></td>
                  <td data-label="Show as">
                    <select value={defaultType(a)} onChange={(e) => void setMeta(a.user_id, { partner_type: e.target.value })} style={{ ...inp, minWidth: 150 }}>
                      {TYPE_OPTIONS.map((o) => <option key={o} value={o} style={optStyle}>{o}</option>)}
                    </select>
                  </td>
                  <td data-label="Featured"><label style={{ display: 'inline-flex', alignItems: 'center', gap: 6, cursor: 'pointer' }}><input type="checkbox" checked={!!a.public_featured} onChange={(e) => void setMeta(a.user_id, { featured: e.target.checked })} /> ★</label></td>
                  <td><button className="btn btn--sm" style={danger} onClick={() => void rejectLogo(a)}>Reject</button></td>
                </tr>
              )}
            />
          </div>
          <div>
            <h3 className="gold-text" style={{ margin: '8px 0 4px' }}>Published from dashboards</h3>
            <p className="msub" style={{ margin: '0 0 10px' }}>These appear on the public page without going through the Records approval step. Unpublish any that should not be public.</p>
            <EcoTable<EcoAcct>
              head={['Organization', 'Role', 'Shown as', '']}
              rows={publishedLogos}
              pageSize={8}
              searchPlaceholder="Search organization…"
              searchText={(a) => `${a.org_name} ${a.email} ${a.role}`}
              renderRow={(a) => (
                <tr key={a.user_id}>
                  <td data-label="Organization" className="admin-cell--wrap"><strong>{a.org_name}</strong><div className="msub" style={{ fontSize: 12 }}>{a.email}</div></td>
                  <td data-label="Role" style={{ textTransform: 'capitalize' }}>{a.role}</td>
                  <td data-label="Shown as">{defaultType(a)}</td>
                  <td><button className="btn btn--sm" style={danger} onClick={() => void unpublishOne(a.user_id)}>Unpublish</button></td>
                </tr>
              )}
            />
          </div>
        </>
      )}

      {/* ================= PAGE CONTENT ================= */}
      {sub === 'content' && (!page ? <p className="msub">Loading…</p> : (
        <div style={{ display: 'grid', gap: 16 }}>
          <div className="glass" style={{ padding: '16px 18px', display: 'grid', gap: 12 }}>
            <h3 className="gold-text" style={{ margin: 0 }}>Hero</h3>
            <div style={grid(260)}>
              <label style={lbl}>Hero headline<input value={page.hero.headline} onChange={(e) => setPage({ ...page, hero: { ...page.hero, headline: e.target.value } })} style={inp} /></label>
              <label style={lbl}>Page heading (H1)<input value={page.intro.heading} onChange={(e) => setPage({ ...page, intro: { ...page.intro, heading: e.target.value } })} style={inp} /></label>
            </div>
            <label style={lbl}>Hero sub-text<textarea value={page.hero.subtext} onChange={(e) => setPage({ ...page, hero: { ...page.hero, subtext: e.target.value } })} rows={2} style={{ ...inp, resize: 'vertical' }} /></label>
            <div style={{ display: 'flex', gap: 12, alignItems: 'center', flexWrap: 'wrap' }}>
              {page.hero.image ? <img src={page.hero.image} alt="Hero background preview" style={{ width: 90, height: 56, objectFit: 'cover', borderRadius: 8 }} /> : <span style={{ width: 90, height: 56, borderRadius: 8, display: 'inline-flex', alignItems: 'center', justifyContent: 'center', background: 'rgba(255,255,255,0.05)', border: '1px dashed var(--line)', color: 'var(--muted)', fontSize: 10 }}>No image</span>}
              <label className="btn btn--sm" style={{ cursor: 'pointer' }}>Upload hero background<input type="file" accept="image/png,image/jpeg,image/webp" hidden onChange={async (e) => { const f = e.target.files?.[0] || null; e.target.value = ''; if (!f) return; try { const d = await api.upload<{ url: string }>('admin/upload', f); setPage((pg) => pg ? { ...pg, hero: { ...pg.hero, image: d.url } } : pg) } catch { toast('Upload failed.') } }} /></label>
              {page.hero.image && <button className="btn btn--sm" type="button" onClick={() => setPage({ ...page, hero: { ...page.hero, image: '' } })}>Remove</button>}
            </div>
          </div>

          <div className="glass" style={{ padding: '16px 18px', display: 'grid', gap: 12 }}>
            <h3 className="gold-text" style={{ margin: 0 }}>Introduction &amp; quote</h3>
            <label style={lbl}>Intro text (a blank line starts a new paragraph)<textarea value={page.intro.text} onChange={(e) => setPage({ ...page, intro: { ...page.intro, text: e.target.value } })} rows={7} style={{ ...inp, resize: 'vertical' }} /></label>
            <div style={grid(260)}>
              <label style={lbl}>Quote<textarea value={page.intro.quote} onChange={(e) => setPage({ ...page, intro: { ...page.intro, quote: e.target.value } })} rows={3} style={{ ...inp, resize: 'vertical' }} /></label>
              <label style={lbl}>Quote attribution<input value={page.intro.quote_author} onChange={(e) => setPage({ ...page, intro: { ...page.intro, quote_author: e.target.value } })} style={inp} /></label>
            </div>
          </div>

          <div className="glass" style={{ padding: '16px 18px', display: 'grid', gap: 12 }}>
            <h3 className="gold-text" style={{ margin: 0 }}>Impact figures</h3>
            <p className="msub" style={{ margin: 0 }}>A figure is public only when <strong>Approved</strong> is ticked. Reconcile each one against your records first.</p>
            {page.impact.length === 0 && <p className="msub" style={{ margin: 0 }}>No figures yet.</p>}
            {page.impact.map((s, i) => (
              <div key={i} style={{ display: 'grid', gap: 8, padding: 12, border: '1px solid var(--line)', borderRadius: 10, minWidth: 0 }}>
                <div style={grid(150)}>
                  <label style={lbl}>Value<input value={s.value} onChange={(e) => setImpact(i, { value: e.target.value })} placeholder="e.g. 500" style={inp} /></label>
                  <label style={lbl}>Label<input value={s.label} onChange={(e) => setImpact(i, { label: e.target.value })} placeholder="e.g. Thanksgiving turkeys distributed" style={inp} /></label>
                  <label style={lbl}>Status<select value={s.status} onChange={(e) => setImpact(i, { status: e.target.value as PartnerImpact['status'] })} style={inp}><option style={optStyle} value="">No status</option><option style={optStyle} value="completed">Completed</option><option style={optStyle} value="planned">Planned</option></select></label>
                  <label style={lbl}>Reporting date<input value={s.as_of} onChange={(e) => setImpact(i, { as_of: e.target.value })} placeholder="e.g. November 2026" style={inp} /></label>
                </div>
                <label style={lbl}>Private note (never public)<input value={s.internal_note || ''} onChange={(e) => setImpact(i, { internal_note: e.target.value })} style={inp} /></label>
                <div style={{ display: 'flex', gap: 12, alignItems: 'center', justifyContent: 'space-between', flexWrap: 'wrap' }}>
                  <label style={{ display: 'inline-flex', gap: 8, alignItems: 'center', fontSize: 13, color: 'var(--ivory)' }}><input type="checkbox" checked={!!s.approved} onChange={(e) => setImpact(i, { approved: e.target.checked })} /> Approved (show publicly)</label>
                  <button className="btn btn--sm" type="button" style={danger} onClick={() => removeImpact(i)}>Remove</button>
                </div>
              </div>
            ))}
            {page.impact.length < 8 && <button className="btn btn--sm" type="button" onClick={addImpact} style={{ justifySelf: 'start' }}>+ Add impact figure</button>}
          </div>

          <div className="glass" style={{ padding: '16px 18px', display: 'grid', gap: 12 }}>
            <h3 className="gold-text" style={{ margin: 0 }}>Call to action</h3>
            <div style={grid(220)}>
              <label style={lbl}>Title<input value={page.cta.title} onChange={(e) => setPage({ ...page, cta: { ...page.cta, title: e.target.value } })} style={inp} /></label>
              <label style={lbl}>Button label<input value={page.cta.button_label} onChange={(e) => setPage({ ...page, cta: { ...page.cta, button_label: e.target.value } })} style={inp} /></label>
              <label style={lbl}>Button link<input value={page.cta.button_link} onChange={(e) => setPage({ ...page, cta: { ...page.cta, button_link: e.target.value } })} placeholder="/contact" style={inp} /></label>
            </div>
            <label style={lbl}>Text<textarea value={page.cta.text} onChange={(e) => setPage({ ...page, cta: { ...page.cta, text: e.target.value } })} rows={3} style={{ ...inp, resize: 'vertical' }} /></label>
          </div>

          <div style={{ position: 'sticky', bottom: 0, zIndex: 3, display: 'flex', gap: 12, alignItems: 'center', flexWrap: 'wrap', padding: '12px 14px', borderRadius: 12, background: 'rgba(14,12,8,0.95)', border: '1px solid var(--line)' }}>
            <button className="btn btn--solid btn--sm" type="button" onClick={savePage} disabled={pageBusy}>{pageBusy ? 'Saving…' : 'Save page content'}</button>
            {pageMsg && <span className="msub" style={{ margin: 0, color: pageMsg.includes('Could not') ? '#e08a8a' : 'var(--green-bright)' }}>{pageMsg}</span>}
          </div>
        </div>
      ))}

      {preview && (
        <div onClick={() => setPreview(null)} style={{ position: 'fixed', inset: 0, zIndex: 4000, background: 'rgba(4,4,3,0.9)', display: 'flex', alignItems: 'center', justifyContent: 'center', padding: 24, cursor: 'zoom-out' }}>
          <img src={preview} alt="Logo preview" style={{ maxWidth: '90vw', maxHeight: '85vh', objectFit: 'contain', background: '#fff', borderRadius: 12, padding: 20 }} />
        </div>
      )}

      {/* ================= EDIT / CREATE MODAL ================= */}
      {editing && (
        <div className="modal-overlay open" onClick={(e) => e.target === e.currentTarget && setEditing(null)}>
          <div className="modal" role="dialog" aria-modal="true" aria-label={editing.id ? 'Edit record' : 'Add record'} style={{ maxWidth: 680, width: '96vw', maxHeight: '92vh', overflowY: 'auto', textAlign: 'left', padding: 0, background: 'var(--bg-2, #14130d)' }}>
            <div style={{ position: 'sticky', top: 0, zIndex: 2, background: 'linear-gradient(180deg,#1c1a12,#14130d)', borderBottom: '1px solid var(--line)', padding: '14px 18px', display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 12 }}>
              <h3 className="gold-text" style={{ margin: 0, fontFamily: 'var(--f-serif)' }}>{editing.id ? 'Edit record' : 'Add record'}</h3>
              <button onClick={() => setEditing(null)} aria-label="Close" style={{ width: 34, height: 34, borderRadius: '50%', cursor: 'pointer', background: 'rgba(255,255,255,0.06)', border: '1px solid var(--line)', color: 'var(--ivory)', fontSize: 16 }}>✕</button>
            </div>
            <div style={{ padding: '16px 18px', display: 'grid', gap: 12 }}>
              <div style={{ display: 'flex', gap: 14, alignItems: 'center', flexWrap: 'wrap' }}>
                {editing.logo_url ? <img src={editing.logo_url} alt="Logo preview" style={{ width: 64, height: 64, objectFit: 'contain', background: '#fff', borderRadius: 10, padding: 4 }} /> : <span style={{ width: 64, height: 64, borderRadius: 10, display: 'inline-flex', alignItems: 'center', justifyContent: 'center', background: 'rgba(255,255,255,0.05)', border: '1px dashed var(--line)', color: 'var(--muted)', fontSize: 11 }}>No logo</span>}
                <label className="btn btn--sm" style={{ cursor: 'pointer' }}>{busy ? 'Uploading…' : 'Upload logo'}<input type="file" accept="image/png,image/jpeg,image/webp" hidden onChange={(e) => { const f = e.target.files?.[0] || null; e.target.value = ''; void uploadLogo(f) }} /></label>
                {editing.logo_url && <button className="btn btn--sm" type="button" onClick={() => set({ logo_url: '' })}>Remove logo</button>}
              </div>
              <label style={lbl}>Official name<input value={editing.name || ''} onChange={(e) => set({ name: e.target.value })} style={inp} /></label>
              <div style={grid(200)}>
                <label style={lbl}>Public section<select value={editing.category || 'community'} onChange={(e) => set({ category: e.target.value as PartnerCategory })} style={inp}>{CATEGORIES.map((c) => <option key={c.value} style={optStyle} value={c.value}>{c.label}</option>)}</select></label>
                <label style={lbl}>Designation / role (event-specific)<input list="partner-designations" value={editing.partner_type || ''} onChange={(e) => set({ partner_type: e.target.value })} style={inp} /><datalist id="partner-designations">{DESIGNATIONS.map((t) => <option key={t} value={t} />)}</datalist></label>
                <label style={lbl}>Affiliated entity<input value={editing.affiliated_entity || ''} onChange={(e) => set({ affiliated_entity: e.target.value })} placeholder="e.g. TrendCatch Gives Back Inc." style={inp} /></label>
                <label style={lbl}>Start year<input value={editing.partner_since || ''} onChange={(e) => set({ partner_since: e.target.value })} placeholder="e.g. 2026" style={inp} /></label>
                <label style={lbl}>End year / date (blank = current)<input value={editing.end_date || ''} onChange={(e) => set({ end_date: e.target.value })} placeholder="e.g. 2026 or 2026-12-31" style={inp} /></label>
                <label style={lbl}>Approved destination link<input value={editing.website || ''} onChange={(e) => set({ website: e.target.value })} placeholder="https://…" style={inp} /></label>
                <label style={lbl}>Sort order<input type="number" value={editing.sort_order ?? 0} onChange={(e) => set({ sort_order: Number(e.target.value) })} style={inp} /></label>
                <label style={lbl}>Status<select value={editing.status || 'published'} onChange={(e) => set({ status: e.target.value })} style={inp}><option style={optStyle} value="published">Published</option><option style={optStyle} value="draft">Draft (hidden)</option></select></label>
                <label style={lbl}>Owner approval<select value={editing.approval_status || 'pending'} onChange={(e) => set({ approval_status: e.target.value as PartnerRow['approval_status'] })} style={inp}><option style={optStyle} value="pending">Pending (hidden)</option><option style={optStyle} value="approved">Approved (public)</option></select></label>
              </div>
              <div style={{ display: 'grid', gap: 10, padding: 12, border: '1px solid var(--line)', borderRadius: 10, minWidth: 0 }}>
                <div>
                  <h4 className="gold-text" style={{ margin: 0 }}>Events this sponsor took part in</h4>
                  <p className="msub" style={{ margin: '4px 0 0' }}>One card per sponsor: add every event here instead of creating a second card. Newest shows first on the public page. Mark an event <strong>Planned</strong> until it has actually happened.</p>
                </div>
                {events.length === 0 && <p className="msub" style={{ margin: 0 }}>No events yet.</p>}
                {events.map((ev, i) => (
                  <div key={ev.id ?? `new-${i}`} style={{ display: 'grid', gap: 8, padding: 10, border: '1px dashed var(--line)', borderRadius: 8, minWidth: 0 }}>
                    <label style={lbl}>Event<input value={ev.title} onChange={(e) => setEvent(i, { title: e.target.value })} placeholder="e.g. Thanksgiving 2026 — 500 Turkey Giveaway" maxLength={200} style={inp} /></label>
                    <div style={grid(130)}>
                      <label style={lbl}>Date<input value={ev.event_date || ''} onChange={(e) => setEvent(i, { event_date: e.target.value || null })} placeholder="2026 or 2026-11-22" maxLength={10} style={inp} /></label>
                      <label style={lbl}>Their role<input value={ev.role || ''} onChange={(e) => setEvent(i, { role: e.target.value || null })} placeholder="e.g. Presenting Sponsor" maxLength={120} style={inp} /></label>
                      <label style={lbl}>Status<select value={ev.status || ''} onChange={(e) => setEvent(i, { status: (e.target.value || null) as PartnerEvent['status'] })} style={inp}><option style={optStyle} value="">Not shown</option><option style={optStyle} value="completed">Completed</option><option style={optStyle} value="planned">Planned (not yet happened)</option></select></label>
                    </div>
                    <button className="btn btn--sm" type="button" style={{ ...danger, justifySelf: 'start' }} onClick={() => removeEvent(i)}>Remove event</button>
                  </div>
                ))}
                {events.length < 40 && <button className="btn btn--sm" type="button" onClick={addEvent} style={{ justifySelf: 'start' }}>+ Add event</button>}
              </div>
              <label style={lbl}>Public description<textarea value={editing.blurb || ''} onChange={(e) => set({ blurb: e.target.value })} rows={3} style={{ ...inp, resize: 'vertical' }} /></label>
              <label style={lbl}>Private verification notes (never public)<textarea value={editing.internal_notes || ''} onChange={(e) => set({ internal_notes: e.target.value })} rows={3} placeholder="Agreement, logo permission, who confirmed it and when…" style={{ ...inp, resize: 'vertical', borderStyle: 'dashed' }} /></label>
              {err && <p className="msub" style={{ color: '#e08a8a', margin: 0 }}>{err}</p>}
              <div style={{ display: 'flex', gap: 8, justifyContent: 'flex-end', flexWrap: 'wrap' }}>
                <button className="btn btn--sm" type="button" onClick={() => setEditing(null)}>Cancel</button>
                <button className="btn btn--solid btn--sm" type="button" onClick={save} disabled={busy}>{busy ? 'Saving…' : 'Save record'}</button>
              </div>
            </div>
          </div>
        </div>
      )}
    </div>
  )
}
