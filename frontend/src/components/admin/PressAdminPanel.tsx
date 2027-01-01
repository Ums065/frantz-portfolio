import { useEffect, useState } from 'react'
import { api, type PressItem } from '../../lib/api'

const inp: React.CSSProperties = { padding: '9px 11px', borderRadius: 8, border: '1px solid var(--line)', background: 'rgba(0,0,0,0.25)', color: 'var(--ivory)', fontSize: 14, width: '100%' }
const lbl: React.CSSProperties = { display: 'grid', gap: 4, fontSize: 11, fontWeight: 600, letterSpacing: '.04em', textTransform: 'uppercase', color: 'var(--muted)' }
const hint: React.CSSProperties = { textTransform: 'none', fontWeight: 400 }
const check: React.CSSProperties = { display: 'flex', alignItems: 'center', gap: 8, color: '#d8d3c6', fontSize: 13 }
const opt: React.CSSProperties = { background: '#181509' }
const KINDS = ['youtube', 'instagram', 'website', 'video', 'photo']
const SECTIONS = [
  { key: 'government', label: 'Government & Official Recognitions' },
  { key: 'media', label: 'Published Media & Interviews' },
  { key: 'directory', label: 'Business Directory & Organizational References' },
]
const empty = (): Partial<PressItem> => ({
  kind: 'website', title: '', url: '', thumbnail_url: '', source_name: '', sort_order: 0, is_active: 1,
  show_home: 1, ref_group: 'media', description: '', published_on: '', date_label: '', cta: 'View Original Source',
})

export default function PressAdminPanel() {
  const [rows, setRows] = useState<PressItem[]>([])
  const [view, setView] = useState('all')
  const [editing, setEditing] = useState<Partial<PressItem> | null>(null)
  const [busy, setBusy] = useState(false)
  const [resolving, setResolving] = useState(false)
  const [err, setErr] = useState('')
  const [listErr, setListErr] = useState('')

  const load = () => api.get<{ items: PressItem[] }>('admin/press')
    .then((d) => { setRows(d.items || []); setListErr('') })
    .catch((e) => setListErr(e instanceof Error ? e.message : 'Could not load the press items.'))
  useEffect(() => { load() }, [])
  const set = (patch: Partial<PressItem>) => setEditing((e) => ({ ...(e || {}), ...patch }))
  const open = (item: Partial<PressItem>) => { setEditing(item); setErr('') }

  /* Inside a section the list is shown in the same order as the public page. */
  const inSection = SECTIONS.some((s) => s.key === view)
  const shown = inSection
    ? rows.filter((r) => r.ref_group === view).sort((a, b) =>
        (a.ref_order ?? 0) - (b.ref_order ?? 0) || String(b.published_on || '').localeCompare(String(a.published_on || '')) || b.id - a.id)
    : view === 'home' ? rows.filter((r) => r.show_home) : rows

  const reorder = async (ids: number[]) => {
    setBusy(true)
    try { await api.post('admin/press/reorder', { ids }); await load() }
    catch (e) { setListErr(e instanceof Error ? e.message : 'Could not save the order.') }
    finally { setBusy(false) }
  }
  const move = (index: number, step: number) => {
    const ids = shown.map((r) => r.id)
    ;[ids[index], ids[index + step]] = [ids[index + step], ids[index]]
    void reorder(ids)
  }
  const newestFirst = () => reorder([...shown].sort((a, b) => String(b.published_on || '').localeCompare(String(a.published_on || ''))).map((r) => r.id))

  const fetchDetails = async () => {
    const url = String(editing?.url || '').trim()
    if (!url) { setErr('Paste a URL first.'); return }
    setResolving(true); setErr('')
    try {
      const d = await api.post<{ kind: string; thumbnail: string; title: string; source: string; description?: string; date?: string }>('admin/press/resolve', { url })
      set({
        kind: d.kind || editing?.kind || 'website',
        thumbnail_url: d.thumbnail || editing?.thumbnail_url || '',
        title: editing?.title || d.title || '',
        source_name: editing?.source_name || d.source || '',
        description: editing?.description || d.description || '',
        published_on: editing?.published_on || d.date || '',
      })
      if (!d.thumbnail) setErr('No thumbnail found automatically — add a thumbnail URL manually (common for Instagram).')
    } catch (e) { setErr(e instanceof Error ? e.message : 'Could not read that URL.') } finally { setResolving(false) }
  }
  const save = async () => {
    if (!editing) return
    if (!String(editing.title || '').trim()) { setErr('Title is required.'); return }
    setBusy(true); setErr('')
    try {
      if (editing.id) await api.put(`admin/press/${editing.id}`, editing)
      else await api.post('admin/press', editing)
      setEditing(null); await load()
    } catch (e) { setErr(e instanceof Error ? e.message : 'Could not save.') } finally { setBusy(false) }
  }
  const remove = async (id: number) => {
    if (!window.confirm('Delete this press item?')) return
    try { await api.del(`admin/press/${id}`); await load() }
    catch (e) { setListErr(e instanceof Error ? e.message : 'Could not delete.') }
  }

  const sectionLabel = (key?: string) => SECTIONS.find((s) => s.key === key)?.label || '—'
  const views = [
    { key: 'all', label: 'All', n: rows.length },
    ...SECTIONS.map((s) => ({ key: s.key, label: s.label, n: rows.filter((r) => r.ref_group === s.key).length })),
    { key: 'home', label: 'Home popup', n: rows.filter((r) => r.show_home).length },
  ]

  return (
    <div>
      <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 12, flexWrap: 'wrap' }}>
        <div>
          <h3 className="gold-text" style={{ margin: 0 }}>Press &amp; Records ({rows.length})</h3>
          <p style={{ color: 'var(--muted)', fontSize: 13, margin: '4px 0 0' }}>
            One list for the Press, Recognition &amp; Public Records page and the home “Featured In” popup. Open a section below to change its order.
          </p>
        </div>
        <button className="btn btn--solid btn--sm" onClick={() => open({ ...empty(), ref_group: inSection ? view : 'media' })}>＋ Add Item</button>
      </div>

      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', marginTop: 14 }}>
        {views.map((v) => (
          <button key={v.key} type="button" className={`btn btn--sm${view === v.key ? ' btn--solid' : ''}`} aria-pressed={view === v.key} onClick={() => setView(v.key)}>
            {v.label} ({v.n})
          </button>
        ))}
        {inSection && shown.length > 1 && <button type="button" className="btn btn--sm" disabled={busy} onClick={newestFirst}>Sort newest first</button>}
      </div>
      {listErr && <p className="msub" style={{ color: '#e08a8a' }}>{listErr}</p>}

      <div className="admin-table-wrap" style={{ marginTop: 14 }}>
        <table className="admin-table">
          <thead><tr>{inSection && <th>Order</th>}<th>Title</th><th>Source</th><th>Date</th><th>Page section</th><th>Home</th><th>Active</th><th></th></tr></thead>
          <tbody>
            {shown.length === 0 ? <tr><td colSpan={8} className="msub" style={{ padding: 16 }}>No items here yet.</td></tr> : shown.map((r, i) => (
              <tr key={r.id} onClick={() => open({ ...r })} style={{ cursor: 'pointer' }}>
                {inSection && (
                  <td onClick={(e) => e.stopPropagation()} style={{ whiteSpace: 'nowrap' }}>
                    <button type="button" className="btn btn--sm" disabled={busy || i === 0} onClick={() => move(i, -1)} aria-label={`Move up: ${r.title}`}>↑</button>{' '}
                    <button type="button" className="btn btn--sm" disabled={busy || i === shown.length - 1} onClick={() => move(i, 1)} aria-label={`Move down: ${r.title}`}>↓</button>
                  </td>
                )}
                <td><strong>{r.title}</strong></td>
                <td className="msub">{r.source_name || '—'}</td>
                <td className="msub">{r.published_on || '—'}</td>
                <td className="msub">{sectionLabel(r.ref_group)}</td>
                <td>{r.show_home ? '✓' : '—'}</td>
                <td>{r.is_active ? '✓' : '—'}</td>
                <td onClick={(e) => e.stopPropagation()}><button className="btn btn--sm" style={{ color: '#e08a8a', borderColor: '#e08a8a' }} onClick={() => remove(r.id)}>Delete</button></td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      {editing && (
        <div className="modal-overlay open" onClick={(e) => e.target === e.currentTarget && setEditing(null)}>
          <div className="modal" style={{ maxWidth: 560, maxHeight: '90vh', overflowY: 'auto' }}>
            <button type="button" className="close" onClick={() => setEditing(null)} aria-label="Close"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" strokeWidth={2}><path d="M6 6l12 12M18 6L6 18" /></svg></button>
            <h3 className="gold-text">{editing.id ? 'Edit Press Item' : 'Add Press Item'}</h3>
            <div style={{ display: 'grid', gap: 12, marginTop: 12 }}>
              <label style={lbl}>Link (YouTube, Instagram, article, …)
                <div style={{ display: 'flex', gap: 8 }}>
                  <input style={inp} value={editing.url || ''} onChange={(e) => set({ url: e.target.value })} placeholder="https://…" />
                  <button className="btn btn--sm" type="button" onClick={fetchDetails} disabled={resolving}>{resolving ? '…' : 'Fetch'}</button>
                </div>
              </label>
              <label style={lbl}>Title<input style={inp} value={editing.title || ''} onChange={(e) => set({ title: e.target.value })} /></label>
              <label style={lbl}>Section on the Press &amp; Records page
                <select style={inp} value={editing.ref_group || ''} onChange={(e) => set({ ref_group: e.target.value })}>
                  {SECTIONS.map((s) => <option key={s.key} value={s.key} style={opt}>{s.label}</option>)}
                  <option value="" style={opt}>Do not show on that page</option>
                </select></label>
              <label style={lbl}>Description <span style={hint}>(shown on the Press &amp; Records card; only what the source says)</span>
                <textarea style={{ ...inp, minHeight: 90 }} value={editing.description || ''} onChange={(e) => set({ description: e.target.value })} /></label>
              <div style={{ display: 'flex', gap: 10 }}>
                <label style={{ ...lbl, flex: 1 }}>Source<input style={inp} value={editing.source_name || ''} onChange={(e) => set({ source_name: e.target.value })} placeholder="e.g. Forbes" /></label>
                <label style={{ ...lbl, flex: 1 }}>Published date<input type="date" style={inp} value={editing.published_on || ''} onChange={(e) => set({ published_on: e.target.value, date_label: '' })} /></label>
              </div>
              <label style={lbl}>Date wording <span style={hint}>(optional, replaces the date on the card, e.g. “Gala: March 22, 2026”)</span>
                <input style={inp} value={editing.date_label || ''} onChange={(e) => set({ date_label: e.target.value })} /></label>
              <label style={lbl}>Button text
                <select style={inp} value={editing.cta || 'View Original Source'} onChange={(e) => set({ cta: e.target.value })}>
                  {['View Original Source', 'Read Original Interview'].map((c) => <option key={c} value={c} style={opt}>{c}</option>)}
                </select></label>
              {editing.thumbnail_url ? <img src={editing.thumbnail_url} alt="Thumbnail" style={{ width: '100%', maxHeight: 180, objectFit: 'cover', borderRadius: 10, border: '1px solid var(--line)' }} /> : null}
              <label style={lbl}>Thumbnail URL <span style={hint}>(home popup only; auto-filled)</span>
                <input style={inp} value={editing.thumbnail_url || ''} onChange={(e) => set({ thumbnail_url: e.target.value })} placeholder="https://…/image.jpg" /></label>
              <div style={{ display: 'flex', gap: 10 }}>
                <label style={{ ...lbl, flex: 1 }}>Kind
                  <select style={inp} value={editing.kind || 'website'} onChange={(e) => set({ kind: e.target.value })}>
                    {KINDS.map((k) => <option key={k} value={k} style={opt}>{k}</option>)}
                  </select></label>
                <label style={{ ...lbl, flex: 1 }}>Home popup order<input type="number" style={inp} value={editing.sort_order ?? 0} onChange={(e) => set({ sort_order: Number(e.target.value) })} /></label>
              </div>
              <label style={check}><input type="checkbox" checked={!!editing.show_home} onChange={(e) => set({ show_home: e.target.checked ? 1 : 0 })} /> Show in the home “Featured In” popup</label>
              <label style={check}><input type="checkbox" checked={!!editing.is_active} onChange={(e) => set({ is_active: e.target.checked ? 1 : 0 })} /> Active (show on site)</label>
              {err && <p className="msub" style={{ color: '#e08a8a' }}>{err}</p>}
              <button className="btn btn--solid" type="button" onClick={save} disabled={busy}>{busy ? 'Saving…' : 'Save'}</button>
            </div>
          </div>
        </div>
      )}
    </div>
  )
}
