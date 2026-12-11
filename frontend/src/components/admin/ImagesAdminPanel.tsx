import { useEffect, useMemo, useState } from 'react'
import { api, type SiteImage, type SiteImagesPayload } from '../../lib/api'

/* Official Photography Gallery (/photos) + Image Library.
   Every picture uploaded anywhere on the site lands here automatically (descriptive file name,
   optimized, original kept), so its alt text, caption, credit and date can be completed. The
   subset flagged "In /photos gallery" and Published is the public gallery and the image sitemap. */

const inp: React.CSSProperties = { padding: '9px 11px', borderRadius: 8, border: '1px solid var(--line)', background: 'rgba(0,0,0,0.25)', color: 'var(--ivory)', fontSize: 14, width: '100%' }
const lbl: React.CSSProperties = { display: 'grid', gap: 4, fontSize: 11, fontWeight: 600, letterSpacing: '.04em', textTransform: 'uppercase', color: 'var(--muted)' }
const hint: React.CSSProperties = { textTransform: 'none', fontWeight: 400, letterSpacing: 0, fontSize: 12, color: 'var(--muted)' }
const chip = (bad: boolean): React.CSSProperties => ({ display: 'inline-block', padding: '2px 8px', borderRadius: 999, fontSize: 11, fontWeight: 600, border: `1px solid ${bad ? '#e08a8a' : 'var(--gold-line)'}`, color: bad ? '#e08a8a' : 'var(--gold-light)' })

const kb = (n: number) => (n >= 1048576 ? `${(n / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(n / 1024))} KB`)
const slug = (s: string) => s.normalize('NFKD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 80)

type Form = Partial<SiteImage> & { file_name?: string; _file?: File | null }
const blank = (inGallery: boolean): Form => ({
  title: '', alt_text: '', caption: '', description: '', credit: '', rights: '', taken_date: '', category: '',
  in_gallery: inGallery ? 1 : 0, status: 'draft', authentic_confirmed: 0, sort_order: 0, file_name: '', _file: null,
})

export default function ImagesAdminPanel() {
  const [data, setData] = useState<SiteImagesPayload | null>(null)
  const [scope, setScope] = useState<'gallery' | 'all' | 'attention'>('gallery')
  const [editing, setEditing] = useState<Form | null>(null)
  const [nameTouched, setNameTouched] = useState(false)
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState('')
  const [note, setNote] = useState('')
  const [q, setQ] = useState('')

  const load = () => api.get<SiteImagesPayload>('admin/images').then(setData).catch((e) => setErr(e instanceof Error ? e.message : 'Could not load images.'))
  useEffect(() => { load() }, [])

  const cats = data?.categories ?? []
  const items = data?.items ?? []
  const shown = useMemo(() => {
    const needle = q.trim().toLowerCase()
    return items.filter((i) => {
      if (scope === 'gallery' && !i.in_gallery) return false
      if (scope === 'attention' && !(i.missing_alt || i.name_generic)) return false
      return !needle || `${i.filename} ${i.title} ${i.alt_text} ${i.caption}`.toLowerCase().includes(needle)
    })
  }, [items, scope, q])

  const set = (patch: Form) => setEditing((e) => ({ ...(e || {}), ...patch }))
  const isNew = !!editing && !editing.id
  const finalName = editing ? (slug(editing.file_name || '') || '…') : ''

  const save = async () => {
    if (!editing) return
    setBusy(true); setErr('')
    try {
      const fields: Record<string, string> = {
        title: editing.title || '', alt_text: editing.alt_text || '', caption: editing.caption || '', description: editing.description || '',
        credit: editing.credit || '', rights: editing.rights || '', taken_date: editing.taken_date || '', category: editing.category || '',
        in_gallery: editing.in_gallery ? '1' : '0', status: editing.status || 'draft',
        authentic_confirmed: editing.authentic_confirmed ? '1' : '0', sort_order: String(editing.sort_order ?? 0),
      }
      if (editing.id) {
        await api.put(`admin/images/${editing.id}`, fields)
      } else {
        if (!editing._file) { setErr('Choose an image file first.'); setBusy(false); return }
        const fd = new FormData()
        fd.append('file', editing._file)
        fd.append('file_name', slug(editing.file_name || ''))
        Object.entries(fields).forEach(([k, v]) => fd.append(k, v))
        await api.postForm('admin/images', fd)
      }
      setEditing(null); setNote('Saved.'); load()
    } catch (e) { setErr(e instanceof Error ? e.message : 'Could not save.') } finally { setBusy(false) }
  }

  const remove = async (i: SiteImage) => {
    if (!window.confirm('Remove this image from the library?\n\nThe file itself stays online at its current address, so links and Google results keep working.')) return
    try { await api.del(`admin/images/${i.id}`); load() } catch (e) { setErr(e instanceof Error ? e.message : 'Could not remove.') }
  }

  const move = async (i: SiteImage, dir: -1 | 1) => {
    const ids = items.filter((x) => x.in_gallery).map((x) => x.id)
    const at = ids.indexOf(i.id)
    const to = at + dir
    if (at < 0 || to < 0 || to >= ids.length) return
    ;[ids[at], ids[to]] = [ids[to], ids[at]]
    try { await api.post('admin/images/reorder', { ids }); load() } catch (e) { setErr(e instanceof Error ? e.message : 'Could not reorder.') }
  }

  const scan = async () => {
    try { const d = await api.post<{ added: number }>('admin/images/scan', {}); setNote(`Scan complete: ${d.added} existing upload${d.added === 1 ? '' : 's'} added to the library.`); load() }
    catch (e) { setErr(e instanceof Error ? e.message : 'Scan failed.') }
  }

  const s = data?.summary
  return (
    <div>
      <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 12, flexWrap: 'wrap' }}>
        <div>
          <h3 className="gold-text" style={{ margin: 0 }}>Photo Gallery &amp; Image Library</h3>
          <p style={{ color: 'var(--muted)', fontSize: 13, margin: '4px 0 0', maxWidth: 720 }}>
            The public <a href="/photos" target="_blank" rel="noopener noreferrer">/photos</a> gallery and every picture uploaded on the site. Files are renamed to a descriptive name, optimized and kept at a permanent address; here you complete the alt text, caption, credit and date.
          </p>
        </div>
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
          <button className="btn btn--sm" onClick={scan} title="Index pictures uploaded before this library existed">Scan existing uploads</button>
          <button className="btn btn--solid btn--sm" onClick={() => { setEditing(blank(scope === 'gallery')); setNameTouched(false); setErr(''); setNote('') }}>＋ Upload photo</button>
        </div>
      </div>

      {s && (
        <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap', margin: '14px 0 6px', fontSize: 13 }}>
          <span style={chip(false)}>{s.gallery_published} published in /photos</span>
          <span style={chip(false)}>{s.gallery_draft} draft in gallery</span>
          <span style={chip(s.missing_alt > 0)}>{s.missing_alt} missing alt text</span>
          <span style={chip(s.generic_names > 0)}>{s.generic_names} generic file names</span>
          <span style={chip(false)}>{s.total} images total</span>
        </div>
      )}

      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center', margin: '10px 0' }}>
        {([['gallery', 'Photo gallery'], ['all', 'All uploaded images'], ['attention', 'Needs attention']] as const).map(([k, label]) => (
          <button key={k} className={`btn btn--sm${scope === k ? ' btn--solid' : ''}`} onClick={() => setScope(k)}>{label}</button>
        ))}
        <input style={{ ...inp, maxWidth: 260, marginLeft: 'auto' }} placeholder="Search name, title, alt text…" value={q} onChange={(e) => setQ(e.target.value)} aria-label="Search images" />
      </div>
      {note && <p className="msub" style={{ color: 'var(--gold-light)' }}>{note}</p>}
      {err && !editing && <p className="msub" style={{ color: '#e08a8a' }}>{err}</p>}

      <div className="admin-table-wrap">
        <table className="admin-table">
          <thead><tr><th>Image</th><th>File name &amp; details</th><th>Category / status</th><th>Health</th><th></th></tr></thead>
          <tbody>
            {data && shown.length === 0 && <tr><td colSpan={5} className="msub" style={{ padding: 16 }}>{scope === 'gallery' ? 'No gallery photos yet. Use “Upload photo” — only authentic, fully described photographs should be published.' : 'Nothing here.'}</td></tr>}
            {shown.map((i) => (
              <tr key={i.id} onClick={() => { setEditing({ ...i, file_name: '' }); setErr(''); setNote('') }} style={{ cursor: 'pointer' }}>
                <td><img src={i.url} alt="" style={{ width: 64, height: 48, objectFit: 'cover', borderRadius: 6 }} loading="lazy" /></td>
                <td>
                  <strong style={{ wordBreak: 'break-all' }}>{i.filename}</strong>
                  <div className="msub">{i.title || <em>no title</em>} · {i.width}×{i.height}px · {kb(i.bytes)}{i.original_bytes > i.bytes ? ` (original ${kb(i.original_bytes)})` : ''}{i.variant_count ? ` · ${i.variant_count} responsive sizes` : ''}</div>
                </td>
                <td>{i.in_gallery ? <>{cats.find((c) => c.key === i.category)?.label || <em>no category</em>}<div className="msub" style={{ textTransform: 'capitalize' }}>{i.status}</div></> : <span className="msub">Library only</span>}</td>
                <td>
                  {i.missing_alt ? <span style={chip(true)}>No alt text</span> : <span style={chip(false)}>Alt ✓</span>}{' '}
                  {i.name_generic ? <span style={chip(true)}>Generic name</span> : null}
                </td>
                <td onClick={(e) => e.stopPropagation()} style={{ whiteSpace: 'nowrap' }}>
                  {scope === 'gallery' && <><button className="btn btn--sm" onClick={() => move(i, -1)} aria-label="Move up">↑</button> <button className="btn btn--sm" onClick={() => move(i, 1)} aria-label="Move down">↓</button> </>}
                  <button className="btn btn--sm" style={{ color: '#e08a8a', borderColor: '#e08a8a' }} onClick={() => remove(i)}>Remove</button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      {editing && (
        <div className="modal-overlay open" onClick={(e) => e.target === e.currentTarget && setEditing(null)}>
          <div className="modal" style={{ maxWidth: 640, maxHeight: '92vh', overflowY: 'auto' }}>
            <button type="button" className="close" onClick={() => setEditing(null)} aria-label="Close"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" strokeWidth={2}><path d="M6 6l12 12M18 6L6 18" /></svg></button>
            <h3 className="gold-text">{isNew ? 'Upload photo' : 'Edit image details'}</h3>
            <div style={{ display: 'grid', gap: 12, marginTop: 12 }}>
              {isNew ? (
                <>
                  <label style={lbl}>Image file <span style={hint}>(JPG, PNG or WebP, up to 12 MB — it is resized and converted to WebP automatically; your original is kept)</span>
                    <input type="file" accept="image/jpeg,image/png,image/webp" style={inp} onChange={(e) => {
                      const f = e.target.files?.[0] || null
                      const guess = f ? slug(f.name.replace(/\.[^.]+$/, '')) : ''
                      set({ _file: f, ...(!nameTouched && !editing.file_name ? { file_name: guess } : {}) })
                    }} />
                  </label>
                  <label style={lbl}>Descriptive file name <span style={hint}>(who / what, context, year — lowercase, hyphens)</span>
                    <input style={inp} value={editing.file_name || ''} placeholder="frantz-coutard-executive-portrait" onChange={(e) => { setNameTouched(true); set({ file_name: e.target.value }) }} />
                    <span style={hint}>Will be saved as <b>{finalName}.webp</b>. Names like IMG_7858 or photo1 are rejected. The address never changes after upload.</span>
                  </label>
                </>
              ) : (
                <div style={{ display: 'flex', gap: 12, alignItems: 'center' }}>
                  <img src={editing.url} alt="" style={{ width: 120, maxHeight: 120, objectFit: 'cover', borderRadius: 8 }} />
                  <div style={{ fontSize: 13, color: 'var(--muted)', wordBreak: 'break-all' }}>
                    <b style={{ color: 'var(--ivory)' }}>{editing.filename}</b><br />{editing.url}<br />
                    The file name and address are permanent so Google keeps the image it already knows.
                  </div>
                </div>
              )}

              <label style={lbl}>Title<input style={inp} value={editing.title || ''} onChange={(e) => set({ title: e.target.value })} /></label>
              <label style={lbl}>Alternative text (alt) <span style={hint}>— describe what the photograph actually shows, e.g. “Frantz Coutard wearing a navy suit and glasses”. Required to publish.</span>
                <input style={inp} maxLength={300} value={editing.alt_text || ''} onChange={(e) => set({ alt_text: e.target.value })} /></label>
              <label style={lbl}>Visible caption <span style={hint}>— shown under the photo. Required to publish.</span>
                <input style={inp} maxLength={400} value={editing.caption || ''} onChange={(e) => set({ caption: e.target.value })} /></label>
              <label style={lbl}>Description<textarea style={{ ...inp, minHeight: 70 }} value={editing.description || ''} onChange={(e) => set({ description: e.target.value })} /></label>
              <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap' }}>
                <label style={{ ...lbl, flex: 1, minWidth: 180 }}>Photographer / credit<input style={inp} value={editing.credit || ''} onChange={(e) => set({ credit: e.target.value })} /></label>
                <label style={{ ...lbl, flex: 1, minWidth: 180 }}>Rights / permission<input style={inp} value={editing.rights || ''} placeholder="e.g. Owned by Frantz Coutard" onChange={(e) => set({ rights: e.target.value })} /></label>
                <label style={{ ...lbl, flex: 1, minWidth: 150 }}>Date taken<input type="date" style={inp} value={editing.taken_date || ''} onChange={(e) => set({ taken_date: e.target.value })} /></label>
              </div>

              <div style={{ borderTop: '1px solid var(--line)', paddingTop: 12, display: 'grid', gap: 10 }}>
                <label style={{ display: 'flex', alignItems: 'center', gap: 8, color: '#d8d3c6', fontSize: 13 }}>
                  <input type="checkbox" checked={!!editing.in_gallery} onChange={(e) => set({ in_gallery: e.target.checked ? 1 : 0 })} /> Show in the public <b>/photos</b> gallery
                </label>
                {!!editing.in_gallery && (
                  <>
                    <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap' }}>
                      <label style={{ ...lbl, flex: 2, minWidth: 200 }}>Category
                        <select style={inp} value={editing.category || ''} onChange={(e) => set({ category: e.target.value })}>
                          <option value="" style={{ background: '#181509' }}>Choose a category…</option>
                          {cats.map((c) => <option key={c.key} value={c.key} style={{ background: '#181509' }}>{c.label}</option>)}
                        </select></label>
                      <label style={{ ...lbl, flex: 1, minWidth: 140 }}>Status
                        <select style={inp} value={editing.status || 'draft'} onChange={(e) => set({ status: e.target.value })}>
                          <option value="draft" style={{ background: '#181509' }}>Draft (hidden)</option>
                          <option value="published" style={{ background: '#181509' }}>Published</option>
                        </select></label>
                    </div>
                    <label style={{ display: 'flex', alignItems: 'flex-start', gap: 8, color: '#d8d3c6', fontSize: 13 }}>
                      <input type="checkbox" style={{ marginTop: 3 }} checked={!!editing.authentic_confirmed} onChange={(e) => set({ authentic_confirmed: e.target.checked ? 1 : 0 })} />
                      <span>I confirm this is an authentic photograph (not an AI illustration or a planned event shown as completed), the caption and date are accurate, and the site has the right to publish it.</span>
                    </label>
                  </>
                )}
              </div>
              {err && <p className="msub" style={{ color: '#e08a8a' }}>{err}</p>}
              <button className="btn btn--solid" type="button" onClick={save} disabled={busy}>{busy ? 'Saving…' : isNew ? 'Upload & save' : 'Save'}</button>
            </div>
          </div>
        </div>
      )}
    </div>
  )
}
