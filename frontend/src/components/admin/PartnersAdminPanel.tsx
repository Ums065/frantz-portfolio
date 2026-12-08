import { useEffect, useMemo, useState } from 'react'
import { api, type PartnerRow, type PartnerPage, type PartnerImpact, type PartnerCategory } from '../../lib/api'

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
const DESIGNATIONS = ['Corporate & Community Impact Sponsor', 'Community Event Host', 'Community Distribution Partner', 'Local Business & Community Partner', 'Educational Technology Collaboration', 'Retail Technology Client', 'Digital Signage Client', 'Technology Client', 'Affiliated nonprofit']

const inp: React.CSSProperties = { padding: '8px 10px', borderRadius: 8, border: '1px solid var(--line)', background: 'rgba(255,255,255,0.04)', color: 'var(--ivory)', fontSize: 13, width: '100%' }
const lbl: React.CSSProperties = { display: 'grid', gap: 4, fontSize: 11, fontWeight: 600, letterSpacing: '.04em', textTransform: 'uppercase', color: 'var(--muted)' }
const optStyle = { background: '#181509', color: 'var(--ivory)' }

const emptyPartner = (): Partial<PartnerRow> => ({ name: '', logo_url: '', category: 'community', partner_type: '', initiative: '', initiative_status: null, affiliated_entity: '', partner_since: '', end_date: '', website: '', blurb: '', internal_notes: '', approval_status: 'pending', is_featured: 0, is_media_partner: 0, status: 'published', sort_order: 0 })

export default function PartnersAdminPanel() {
  const [rows, setRows] = useState<PartnerRow[]>([])
  const [editing, setEditing] = useState<Partial<PartnerRow> | null>(null)
  const [busy, setBusy] = useState(false); const [msg, setMsg] = useState(''); const [err, setErr] = useState('')
  const [q, setQ] = useState('')
  const [page, setPage] = useState<PartnerPage | null>(null)
  const [pageBusy, setPageBusy] = useState(false); const [pageMsg, setPageMsg] = useState('')
  // Live partner/sponsor accounts (from their dashboards) awaiting logo publication.
  const [ecoAccts, setEcoAccts] = useState<EcoAcct[]>([])
  const [selected, setSelected] = useState<Set<number>>(new Set())
  const [publishing, setPublishing] = useState(false)
  const [preview, setPreview] = useState<string | null>(null)
  const defaultType = (a: EcoAcct) => a.public_type || (a.role === 'sponsor' ? 'Presenting Sponsor' : 'Business Partner')
  const setMeta = async (id: number, patch: { partner_type?: string; featured?: boolean }) => {
    setEcoAccts((list) => list.map((a) => a.user_id === id ? { ...a, ...(patch.partner_type !== undefined ? { public_type: patch.partner_type } : {}), ...(patch.featured !== undefined ? { public_featured: patch.featured ? 1 : 0 } : {}) } : a))
    try { await api.put(`admin/ecosystem/account/${id}/public-meta`, patch) }
    catch (e) { window.fcToast?.(e instanceof Error ? e.message : 'Could not save — please retry.'); await loadEco() }
  }
  const rejectLogo = async (a: EcoAcct) => {
    const note = window.prompt(`Reject ${a.org_name}'s logo? Optionally add a reason for them (e.g. "use a square, transparent PNG"):`, '')
    if (note === null) return
    try { await api.put(`admin/ecosystem/account/${a.user_id}/logo-reject`, { note }); await loadEco() }
    catch (e) { window.fcToast?.(e instanceof Error ? e.message : 'Could not reject the logo.') }
  }

  const loadEco = () => api.get<{ accounts: EcoAcct[] }>('admin/ecosystem/accounts')
    .then((d) => setEcoAccts(d.accounts || [])).catch(() => {})
  const load = () => {
    api.get<{ partners: PartnerRow[] }>('admin/partners').then((d) => setRows(d.partners || [])).catch(() => {})
    api.get<{ page: PartnerPage }>('admin/partners/settings').then((d) => setPage(d.page)).catch(() => {})
    loadEco()
  }
  useEffect(() => { load() }, [])

  // Approved partner/sponsor accounts that uploaded a logo but aren't public yet.
  const pendingLogos = useMemo(
    () => ecoAccts.filter((a) => ['partner', 'sponsor'].includes(a.role) && a.approval_status === 'approved' && a.has_logo && !a.public_listed),
    [ecoAccts],
  )
  const publishedLogos = useMemo(
    () => ecoAccts.filter((a) => ['partner', 'sponsor'].includes(a.role) && a.public_listed),
    [ecoAccts],
  )
  const toggleSel = (id: number) => setSelected((s) => { const n = new Set(s); n.has(id) ? n.delete(id) : n.add(id); return n })
  const allSel = pendingLogos.length > 0 && pendingLogos.every((a) => selected.has(a.user_id))
  const toggleAll = () => setSelected(allSel ? new Set() : new Set(pendingLogos.map((a) => a.user_id)))
  const publishSelected = async () => {
    const ids = pendingLogos.filter((a) => selected.has(a.user_id)).map((a) => a.user_id)
    if (ids.length === 0) return
    if (!window.confirm(`Publish ${ids.length} partner logo${ids.length === 1 ? '' : 's'} to the public Partners page? They become visible immediately.`)) return
    setPublishing(true)
    let failed = 0
    try {
      for (const id of ids) {
        const acct = pendingLogos.find((a) => a.user_id === id)
        try {
          // Persist the type shown in the table so the public page matches it.
          if (acct && !acct.public_type) await api.put(`admin/ecosystem/account/${id}/public-meta`, { partner_type: defaultType(acct) })
          await api.put(`admin/ecosystem/account/${id}/listing`, { listed: true })
        } catch { failed++ }
      }
      setSelected(new Set()); await loadEco()
      if (failed) window.fcToast?.(`${failed} could not be published — please retry.`)
    } finally { setPublishing(false) }
  }
  const unpublishOne = async (id: number) => {
    if (!window.confirm('Remove this partner from the public Partners page?')) return
    try { await api.put(`admin/ecosystem/account/${id}/listing`, { listed: false }); await loadEco() } catch { /* ignore */ }
  }

  const filtered = useMemo(() => {
    const n = q.trim().toLowerCase()
    return rows.filter((r) => !n || `${r.name} ${r.partner_type || ''} ${r.initiative || ''} ${catLabel(r.category)}`.toLowerCase().includes(n))
  }, [rows, q])

  const pendingCount = rows.filter((r) => r.category !== 'internal' && r.approval_status !== 'approved' && r.status === 'published').length

  const set = (patch: Partial<PartnerRow>) => setEditing((e) => ({ ...(e || {}), ...patch }))

  const save = async () => {
    if (!editing) return
    setErr(''); setMsg('')
    if (!String(editing.name || '').trim()) { setErr('Partner name is required.'); return }
    setBusy(true)
    try {
      if (editing.id) await api.put(`admin/partner/${editing.id}`, editing)
      else await api.post('admin/partner', editing)
      setMsg('Saved.'); setEditing(null); load()
    } catch (e) { setErr(e instanceof Error ? e.message : 'Could not save the partner.') } finally { setBusy(false) }
  }
  const remove = async (id: number) => {
    if (!window.confirm('Remove this partner?')) return
    try { await api.del(`admin/partner/${id}`); load() } catch { /* ignore */ }
  }
  const uploadLogo = async (file: File | null) => {
    if (!file) return
    setBusy(true)
    try { const d = await api.upload<{ url: string }>('admin/upload', file); set({ logo_url: d.url }) }
    catch (e) { setErr(e instanceof Error ? e.message : 'Logo upload failed.') } finally { setBusy(false) }
  }
  const savePage = async () => {
    if (!page) return
    setPageBusy(true); setPageMsg('')
    try { const d = await api.put<{ page: PartnerPage }>('admin/partners/settings', page); setPage(d.page); setPageMsg('Page content saved.') }
    catch { setPageMsg('Could not save page content.') } finally { setPageBusy(false) }
  }
  const setImpact = (i: number, patch: Partial<PartnerImpact>) => setPage((p) => p ? { ...p, impact: p.impact.map((s, idx) => idx === i ? { ...s, ...patch } : s) } : p)
  const addImpact = () => setPage((p) => p ? { ...p, impact: [...p.impact, { value: '', label: '', status: '', as_of: '', approved: false, internal_note: '' }] } : p)
  const removeImpact = (i: number) => setPage((p) => p ? { ...p, impact: p.impact.filter((_, idx) => idx !== i) } : p)
  const setApproval = async (r: PartnerRow, approved: boolean) => {
    try { await api.put(`admin/partner/${r.id}/approval`, { approved }); load() }
    catch (e) { window.fcToast?.(e instanceof Error ? e.message : 'Could not change approval.') }
  }

  return (
    <div style={{ display: 'grid', gap: 22 }}>
      {/* Logos awaiting publication — partners/sponsors who uploaded a logo from
          their dashboard and were approved. Bulk-select and publish to /partner. */}
      <div className="glass" style={{ padding: '16px 20px' }}>
        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 12, flexWrap: 'wrap' }}>
          <div>
            <h3 className="gold-text" style={{ margin: 0 }}>Logos Awaiting Publication ({pendingLogos.length})</h3>
            <p style={{ color: 'var(--muted)', fontSize: 13, margin: '4px 0 0' }}>Approved partners & sponsors who uploaded a logo. Select and publish to show them on the public Partners page.</p>
          </div>
          <button className="btn btn--solid btn--sm" type="button" disabled={publishing || pendingLogos.filter((a) => selected.has(a.user_id)).length === 0} onClick={publishSelected}>
            {publishing ? 'Publishing…' : `Publish selected (${pendingLogos.filter((a) => selected.has(a.user_id)).length})`}
          </button>
        </div>
        {pendingLogos.length === 0 ? (
          <p className="msub" style={{ marginTop: 12 }}>Nothing waiting — all approved partner/sponsor logos are published. ✓</p>
        ) : (
          <div className="admin-table-wrap" style={{ marginTop: 12 }}>
            <table className="admin-table">
              <thead><tr>
                <th style={{ width: 34 }}><input type="checkbox" checked={allSel} onChange={toggleAll} aria-label="Select all" /></th>
                <th>Logo</th><th>Organization</th><th>Show as (type)</th><th>Featured</th><th></th>
              </tr></thead>
              <tbody>{pendingLogos.map((a) => (
                <tr key={a.user_id}>
                  <td><input type="checkbox" checked={selected.has(a.user_id)} onChange={() => toggleSel(a.user_id)} /></td>
                  <td>
                    {a.logo_url
                      ? <img src={a.logo_url} alt={`${a.org_name} logo`} onClick={() => setPreview(a.logo_url || null)} title="Click to enlarge" style={{ width: 46, height: 46, objectFit: 'contain', background: '#fff', borderRadius: 8, cursor: 'zoom-in' }} />
                      : <span className="msub">—</span>}
                  </td>
                  <td><strong>{a.org_name}</strong><div className="msub" style={{ fontSize: 12, textTransform: 'capitalize' }}>{a.role} · {a.email}</div></td>
                  <td>
                    <select value={defaultType(a)} onChange={(e) => void setMeta(a.user_id, { partner_type: e.target.value })} style={{ ...inp, minWidth: 150 }}>
                      {TYPE_OPTIONS.map((o) => <option key={o} value={o} style={optStyle}>{o}</option>)}
                    </select>
                  </td>
                  <td><label style={{ display: 'inline-flex', alignItems: 'center', gap: 6, cursor: 'pointer' }}><input type="checkbox" checked={!!a.public_featured} onChange={(e) => void setMeta(a.user_id, { featured: e.target.checked })} /> ★</label></td>
                  <td><button className="btn btn--sm" style={{ color: '#e08a8a', borderColor: '#e08a8a' }} onClick={() => void rejectLogo(a)}>Reject</button></td>
                </tr>
              ))}</tbody>
            </table>
          </div>
        )}
        {publishedLogos.length > 0 && (
          <details style={{ marginTop: 12 }}>
            <summary style={{ cursor: 'pointer', color: 'var(--muted)', fontSize: 13 }}>Published from dashboards ({publishedLogos.length})</summary>
            <div style={{ display: 'grid', gap: 6, marginTop: 8 }}>
              {publishedLogos.map((a) => (
                <div key={a.user_id} style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 10, fontSize: 13 }}>
                  <span>{a.org_name} <span className="msub" style={{ textTransform: 'capitalize' }}>· {a.role}</span></span>
                  <button className="btn btn--sm" style={{ color: '#e08a8a', borderColor: '#e08a8a' }} onClick={() => unpublishOne(a.user_id)}>Unpublish</button>
                </div>
              ))}
            </div>
          </details>
        )}
      </div>

      {preview && (
        <div onClick={() => setPreview(null)} style={{ position: 'fixed', inset: 0, zIndex: 4000, background: 'rgba(4,4,3,0.9)', display: 'flex', alignItems: 'center', justifyContent: 'center', padding: 24, cursor: 'zoom-out' }}>
          <img src={preview} alt="Logo preview" style={{ maxWidth: '90vw', maxHeight: '85vh', objectFit: 'contain', background: '#fff', borderRadius: 12, padding: 20 }} />
        </div>
      )}

      {/* Page content */}
      {page && (
        <div className="glass" style={{ padding: '16px 20px' }}>
          <h3 className="gold-text" style={{ marginTop: 0 }}>Partnerships Page Content</h3>
          <p style={{ color: 'var(--muted)', fontSize: 13, marginTop: 0 }}>The wording and impact figures on the public /partner page. Impact figures stay hidden until you tick <strong>Approved</strong>.</p>
          <div style={{ display: 'grid', gap: 10, gridTemplateColumns: 'repeat(auto-fit,minmax(220px,1fr))' }}>
            <label style={lbl}>Hero headline<input value={page.hero.headline} onChange={(e) => setPage({ ...page, hero: { ...page.hero, headline: e.target.value } })} style={inp} /></label>
            <label style={lbl}>Page heading (H1)<input value={page.intro.heading} onChange={(e) => setPage({ ...page, intro: { ...page.intro, heading: e.target.value } })} style={inp} /></label>
            <label style={{ ...lbl, gridColumn: '1 / -1' }}>Hero sub-text<textarea value={page.hero.subtext} onChange={(e) => setPage({ ...page, hero: { ...page.hero, subtext: e.target.value } })} rows={2} style={{ ...inp, resize: 'vertical' }} /></label>
            <label style={{ ...lbl, gridColumn: '1 / -1' }}>Intro text (a blank line starts a new paragraph)<textarea value={page.intro.text} onChange={(e) => setPage({ ...page, intro: { ...page.intro, text: e.target.value } })} rows={7} style={{ ...inp, resize: 'vertical' }} /></label>
            <label style={{ ...lbl, gridColumn: '1 / -1' }}>Quote<textarea value={page.intro.quote} onChange={(e) => setPage({ ...page, intro: { ...page.intro, quote: e.target.value } })} rows={2} style={{ ...inp, resize: 'vertical' }} /></label>
            <label style={lbl}>Quote attribution<input value={page.intro.quote_author} onChange={(e) => setPage({ ...page, intro: { ...page.intro, quote_author: e.target.value } })} style={inp} /></label>
          </div>
          <div style={{ display: 'flex', gap: 12, alignItems: 'center', marginTop: 10, flexWrap: 'wrap' }}>
            {page.hero.image ? <img src={page.hero.image} alt="Hero background preview" style={{ width: 90, height: 56, objectFit: 'cover', borderRadius: 8 }} /> : <span style={{ width: 90, height: 56, borderRadius: 8, display: 'inline-flex', alignItems: 'center', justifyContent: 'center', background: 'rgba(255,255,255,0.05)', border: '1px dashed var(--line)', color: 'var(--muted)', fontSize: 10 }}>No image</span>}
            <label className="btn btn--sm" style={{ cursor: 'pointer' }}>Upload hero background<input type="file" accept="image/png,image/jpeg,image/webp" hidden onChange={async (e) => { const f = e.target.files?.[0] || null; e.target.value = ''; if (!f) return; try { const d = await api.upload<{ url: string }>('admin/upload', f); setPage((pg) => pg ? { ...pg, hero: { ...pg.hero, image: d.url } } : pg) } catch { /* ignore */ } }} /></label>
            {page.hero.image && <button className="btn btn--sm" type="button" onClick={() => setPage({ ...page, hero: { ...page.hero, image: '' } })}>Remove</button>}
          </div>
          <div style={{ marginTop: 14, fontSize: 11, fontWeight: 700, letterSpacing: '.06em', textTransform: 'uppercase', color: 'var(--muted)' }}>Impact figures (public only when Approved)</div>
          <div style={{ display: 'grid', gap: 10, marginTop: 6 }}>
            {page.impact.map((s, i) => (
              <div key={i} style={{ display: 'grid', gap: 6, padding: 10, border: '1px solid var(--line)', borderRadius: 10 }}>
                <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                  <input value={s.value} onChange={(e) => setImpact(i, { value: e.target.value })} placeholder="Value (e.g. 500)" style={{ ...inp, flex: '0 0 110px' }} />
                  <input value={s.label} onChange={(e) => setImpact(i, { label: e.target.value })} placeholder="Label (e.g. Thanksgiving turkeys distributed)" style={{ ...inp, minWidth: 0, flex: '1 1 200px' }} />
                  <select value={s.status} onChange={(e) => setImpact(i, { status: e.target.value as PartnerImpact['status'] })} style={{ ...inp, flex: '0 0 130px' }}><option style={optStyle} value="">No status</option><option style={optStyle} value="completed">Completed</option><option style={optStyle} value="planned">Planned</option></select>
                  <input value={s.as_of} onChange={(e) => setImpact(i, { as_of: e.target.value })} placeholder="Reporting date" style={{ ...inp, flex: '0 0 150px' }} />
                </div>
                <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
                  <input value={s.internal_note || ''} onChange={(e) => setImpact(i, { internal_note: e.target.value })} placeholder="Private note (never public)" style={{ ...inp, minWidth: 0, flex: '1 1 220px' }} />
                  <label style={{ display: 'inline-flex', gap: 6, alignItems: 'center', fontSize: 13, color: 'var(--ivory)' }}><input type="checkbox" checked={!!s.approved} onChange={(e) => setImpact(i, { approved: e.target.checked })} /> Approved (show publicly)</label>
                  <button className="btn btn--sm" type="button" style={{ color: '#e08a8a', borderColor: '#e08a8a' }} onClick={() => removeImpact(i)}>Remove</button>
                </div>
              </div>
            ))}
            {page.impact.length < 8 && <button className="btn btn--sm" type="button" onClick={addImpact} style={{ justifySelf: 'start' }}>+ Add impact figure</button>}
          </div>
          <div style={{ display: 'grid', gap: 10, gridTemplateColumns: 'repeat(auto-fit,minmax(220px,1fr))', marginTop: 14 }}>
            <label style={lbl}>CTA title<input value={page.cta.title} onChange={(e) => setPage({ ...page, cta: { ...page.cta, title: e.target.value } })} style={inp} /></label>
            <label style={lbl}>CTA button label<input value={page.cta.button_label} onChange={(e) => setPage({ ...page, cta: { ...page.cta, button_label: e.target.value } })} style={inp} /></label>
            <label style={lbl}>CTA button link<input value={page.cta.button_link} onChange={(e) => setPage({ ...page, cta: { ...page.cta, button_link: e.target.value } })} style={inp} /></label>
            <label style={{ ...lbl, gridColumn: '1 / -1' }}>CTA text<textarea value={page.cta.text} onChange={(e) => setPage({ ...page, cta: { ...page.cta, text: e.target.value } })} rows={3} style={{ ...inp, resize: 'vertical' }} /></label>
          </div>
          <div style={{ display: 'flex', gap: 10, marginTop: 12, alignItems: 'center' }}>
            <button className="btn btn--solid btn--sm" type="button" onClick={savePage} disabled={pageBusy}>{pageBusy ? 'Saving…' : 'Save Page Content'}</button>
            {pageMsg && <span className="msub" style={{ color: pageMsg.includes('Could not') ? '#e08a8a' : 'var(--green-bright)' }}>{pageMsg}</span>}
          </div>
        </div>
      )}

      {/* Partners list */}
      <div>
        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 12, flexWrap: 'wrap' }}>
          <h3 className="gold-text" style={{ margin: 0 }}>Relationship Records ({rows.length})</h3>
          <button className="btn btn--solid btn--sm" type="button" onClick={() => { setEditing(emptyPartner()); setErr(''); setMsg('') }}>＋ Add Record</button>
        </div>
        <p className="msub" style={{ margin: '8px 0 0' }}>
          Nothing appears on the public page until it is <strong>Approved</strong> (and Published). Confirm the legal name, role, date and logo permission with Frantz first.
          {pendingCount > 0 && <> <strong style={{ color: '#f0c450' }}>{pendingCount} record{pendingCount === 1 ? ' is' : 's are'} awaiting approval.</strong></>}
        </p>
        <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder="Search name, category, designation…" style={{ ...inp, margin: '12px 0', maxWidth: 360 }} />
        {filtered.length === 0 ? <p className="msub">No records.</p> : (
          <div className="admin-table-wrap">
            <table className="admin-table">
              <thead><tr><th></th><th>Name</th><th>Section</th><th>Designation / initiative</th><th>Year</th><th>Approval</th><th>Status</th><th></th></tr></thead>
              <tbody>{filtered.map((r) => (
                <tr key={r.id} onClick={() => { setEditing({ ...r }); setErr(''); setMsg('') }} style={{ cursor: 'pointer' }}>
                  <td>{r.logo_url ? <img src={r.logo_url} alt={r.name ? `${r.name} logo` : 'Partner logo'} style={{ width: 34, height: 34, objectFit: 'contain', background: '#fff', borderRadius: 6 }} /> : <span className="msub">—</span>}</td>
                  <td><strong>{r.name}</strong>{r.affiliated_entity && <div className="msub" style={{ fontSize: 12 }}>via {r.affiliated_entity}</div>}</td>
                  <td>{catLabel(r.category)}</td>
                  <td className="msub" style={{ fontSize: 12 }}>{r.partner_type || '—'}{r.initiative && <div>{r.initiative}{r.initiative_status ? ` (${r.initiative_status})` : ''}</div>}</td>
                  <td>{[r.partner_since, r.end_date].filter(Boolean).join('–') || '—'}</td>
                  <td onClick={(e) => e.stopPropagation()}>
                    {r.category === 'internal'
                      ? <span className="status-pill status-pill--new">Never public</span>
                      : r.approval_status === 'approved'
                        ? <button className="status-pill status-pill--approved" type="button" title="Click to set back to pending" style={{ cursor: 'pointer' }} onClick={() => void setApproval(r, false)}>Approved ✓</button>
                        : <button className="btn btn--solid btn--sm" type="button" title="Approve: makes this record public" onClick={() => { if (window.confirm(`Approve "${r.name}" for the public Partners page? Confirm the name, role, date and logo permission first.`)) void setApproval(r, true) }}>Approve</button>}
                  </td>
                  <td><span className={`status-pill ${r.status === 'published' ? 'status-pill--approved' : 'status-pill--new'}`}>{r.status}</span></td>
                  <td onClick={(e) => e.stopPropagation()}><button className="btn btn--sm" style={{ color: '#e08a8a', borderColor: '#e08a8a' }} onClick={() => remove(r.id)}>Delete</button></td>
                </tr>
              ))}</tbody>
            </table>
          </div>
        )}
      </div>

      {/* Edit / create modal */}
      {editing && (
        <div className="modal-overlay open" onClick={(e) => e.target === e.currentTarget && setEditing(null)}>
          <div className="modal" style={{ maxWidth: 640, width: '96vw', maxHeight: '92vh', overflowY: 'auto', textAlign: 'left', padding: 0, background: 'var(--bg-2, #14130d)' }}>
            <div style={{ position: 'sticky', top: 0, zIndex: 2, background: 'linear-gradient(180deg,#1c1a12,#14130d)', borderBottom: '1px solid var(--line)', padding: '16px 22px', display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 12 }}>
              <h3 className="gold-text" style={{ margin: 0, fontFamily: 'var(--f-serif)' }}>{editing.id ? 'Edit Record' : 'Add Record'}</h3>
              <button onClick={() => setEditing(null)} aria-label="Close" style={{ width: 34, height: 34, borderRadius: '50%', cursor: 'pointer', background: 'rgba(255,255,255,0.06)', border: '1px solid var(--line)', color: 'var(--ivory)', fontSize: 16 }}>✕</button>
            </div>
            <div style={{ padding: '18px 22px', display: 'grid', gap: 12 }}>
              <div style={{ display: 'flex', gap: 14, alignItems: 'center' }}>
                {editing.logo_url ? <img src={editing.logo_url} alt="Logo preview" style={{ width: 64, height: 64, objectFit: 'contain', background: '#fff', borderRadius: 10, padding: 4 }} /> : <span style={{ width: 64, height: 64, borderRadius: 10, display: 'inline-flex', alignItems: 'center', justifyContent: 'center', background: 'rgba(255,255,255,0.05)', border: '1px dashed var(--line)', color: 'var(--muted)', fontSize: 11 }}>No logo</span>}
                <label className="btn btn--sm" style={{ cursor: 'pointer' }}>{busy ? 'Uploading…' : 'Upload logo'}<input type="file" accept="image/png,image/jpeg,image/webp" hidden onChange={(e) => { const f = e.target.files?.[0] || null; e.target.value = ''; uploadLogo(f) }} /></label>
              </div>
              <label style={lbl}>Official name<input value={editing.name || ''} onChange={(e) => set({ name: e.target.value })} style={inp} /></label>
              <div style={{ display: 'grid', gap: 12, gridTemplateColumns: 'repeat(auto-fit,minmax(200px,1fr))' }}>
                <label style={lbl}>Public section<select value={editing.category || 'community'} onChange={(e) => set({ category: e.target.value as PartnerCategory })} style={inp}>{CATEGORIES.map((c) => <option key={c.value} style={optStyle} value={c.value}>{c.label}</option>)}</select></label>
                <label style={lbl}>Designation / role (event-specific)<input list="partner-designations" value={editing.partner_type || ''} onChange={(e) => set({ partner_type: e.target.value })} style={inp} /><datalist id="partner-designations">{DESIGNATIONS.map((t) => <option key={t} value={t} />)}</datalist></label>
                <label style={lbl}>Initiative<input value={editing.initiative || ''} onChange={(e) => set({ initiative: e.target.value })} placeholder="e.g. Thanksgiving 2026 turkey distribution" style={inp} /></label>
                <label style={lbl}>Initiative status<select value={editing.initiative_status || ''} onChange={(e) => set({ initiative_status: (e.target.value || null) as PartnerRow['initiative_status'] })} style={inp}><option style={optStyle} value="">Not shown</option><option style={optStyle} value="completed">Completed</option><option style={optStyle} value="planned">Planned (not yet happened)</option></select></label>
                <label style={lbl}>Affiliated entity<input value={editing.affiliated_entity || ''} onChange={(e) => set({ affiliated_entity: e.target.value })} placeholder="e.g. TrendCatch Gives Back Inc." style={inp} /></label>
                <label style={lbl}>Start year<input value={editing.partner_since || ''} onChange={(e) => set({ partner_since: e.target.value })} placeholder="e.g. 2026" style={inp} /></label>
                <label style={lbl}>End year / date (blank = current)<input value={editing.end_date || ''} onChange={(e) => set({ end_date: e.target.value })} placeholder="e.g. 2026 or 2026-12-31" style={inp} /></label>
                <label style={lbl}>Approved destination link<input value={editing.website || ''} onChange={(e) => set({ website: e.target.value })} placeholder="https://…" style={inp} /></label>
                <label style={lbl}>Sort order<input type="number" value={editing.sort_order ?? 0} onChange={(e) => set({ sort_order: Number(e.target.value) })} style={inp} /></label>
                <label style={lbl}>Status<select value={editing.status || 'published'} onChange={(e) => set({ status: e.target.value })} style={inp}><option style={optStyle} value="published">Published</option><option style={optStyle} value="draft">Draft (hidden)</option></select></label>
                <label style={lbl}>Owner approval<select value={editing.approval_status || 'pending'} onChange={(e) => set({ approval_status: e.target.value as PartnerRow['approval_status'] })} style={inp}><option style={optStyle} value="pending">Pending (hidden)</option><option style={optStyle} value="approved">Approved (public)</option></select></label>
              </div>
              <label style={lbl}>Public description<textarea value={editing.blurb || ''} onChange={(e) => set({ blurb: e.target.value })} rows={3} style={{ ...inp, resize: 'vertical' }} /></label>
              <label style={lbl}>Private verification notes (never public)<textarea value={editing.internal_notes || ''} onChange={(e) => set({ internal_notes: e.target.value })} rows={3} placeholder="Agreement, logo permission, who confirmed it and when…" style={{ ...inp, resize: 'vertical', borderStyle: 'dashed' }} /></label>
              {err && <p className="msub" style={{ color: '#e08a8a', margin: 0 }}>{err}</p>}
              {msg && <p className="msub" style={{ color: 'var(--green-bright)', margin: 0 }}>{msg}</p>}
              <div style={{ display: 'flex', gap: 8, justifyContent: 'flex-end' }}>
                <button className="btn btn--sm" type="button" onClick={() => setEditing(null)}>Cancel</button>
                <button className="btn btn--solid btn--sm" type="button" onClick={save} disabled={busy}>{busy ? 'Saving…' : 'Save Record'}</button>
              </div>
            </div>
          </div>
        </div>
      )}
    </div>
  )
}
