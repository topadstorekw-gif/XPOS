import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import type { ApiError } from '../../api/client';
import { mediaApi } from '../../api/media';
import { can } from '../../auth/RequireAuth';
import type { MediaFileItem, MediaFolderItem, MediaListing, MediaPick, MediaScope } from '../../types/media';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { TextField } from '../ui/TextField';
import { tt } from '../../i18n';

/**
 * «المجلدات» — one picker for every image / attachment field (products, used devices, purchases, expenses…).
 * Windows-style icon grid: folders (item count + thumbnails) and files, breadcrumb + back, search,
 * new folder, upload into the open folder with progress (Idempotency-Key), rename / delete by RBAC.
 * Branch library or the shared library of all branches. Returns the chosen file(s) to the field.
 */
interface Props {
  /** image = JPG/PNG/WEBP only (product photos); any = images + PDF (invoices, receipts) */
  accept: 'image' | 'any';
  multiple?: boolean;
  max?: number;
  title?: string;
  onPick: (files: MediaPick[]) => void;
  onClose: () => void;
}

const LAST = 'xpos.media.last';
const TYPES = { image: ['image/jpeg', 'image/png', 'image/webp'], any: ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'] };
const MAX_MB = 10;

interface Upload { key: string; name: string; pct: number; error?: string }

export function MediaPicker({ accept, multiple = false, max = 1, title = tt("اختيار من المجلدات"), onPick, onClose }: Props) {
  const saved = (() => { try { return JSON.parse(sessionStorage.getItem(LAST) ?? '') as { scope: MediaScope; folder: number | null }; } catch { return null; } })();
  const [scope, setScope] = useState<MediaScope>(saved?.scope ?? 'branch');
  const [folderId, setFolderId] = useState<number | null>(saved?.folder ?? null);
  const [search, setSearch] = useState('');
  const [data, setData] = useState<MediaListing | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [selected, setSelected] = useState<number[]>([]);
  const [folderSel, setFolderSel] = useState<number | null>(null);
  const [uploads, setUploads] = useState<Upload[]>([]);
  const [naming, setNaming] = useState<null | { kind: 'new' | 'folder' | 'file'; id?: number; value: string }>(null);
  const fileRef = useRef<HTMLInputElement>(null);
  const type = accept === 'image' ? 'image' : 'all';

  const load = useCallback(async (keepSel = false) => {
    setLoading(true); setError(null);
    try {
      const d = await mediaApi.list(scope, folderId, search.trim(), type);
      setData(d);
      if (!keepSel) { setSelected([]); setFolderSel(null); }
      sessionStorage.setItem(LAST, JSON.stringify({ scope, folder: folderId }));
    } catch (e) {
      const err = e as ApiError;
      if (err.status === 404 && folderId) { setFolderId(null); return; } // the remembered folder is gone
      setError(err.message);
    } finally {
      setLoading(false);
    }
  }, [scope, folderId, search, type]);

  useEffect(() => { const t = setTimeout(() => void load(), search ? 300 : 0); return () => clearTimeout(t); }, [load, search]);

  const open = (id: number | null) => { setSearch(''); setFolderId(id); };
  const back = () => open(data?.breadcrumb.length && data.breadcrumb.length > 1 ? data.breadcrumb[data.breadcrumb.length - 2].id : null);
  const files = data?.files ?? [];
  const picked = files.filter((f) => selected.includes(f.id));

  function toggle(f: MediaFileItem) {
    setFolderSel(null);
    setSelected((s) => s.includes(f.id) ? s.filter((x) => x !== f.id) : multiple ? (s.length >= max ? s : [...s, f.id]) : [f.id]);
  }
  function choose(list: MediaFileItem[] = picked) {
    if (!list.length) return;
    onPick(list.slice(0, max).map((f) => ({ id: f.id, name: f.name, url: f.url, kind: f.kind })));
    onClose();
  }

  async function uploadFiles(list: File[]) {
    if (!list.length) return;
    const jobs: Upload[] = list.map((f, i) => ({ key: `${Date.now()}-${i}`, name: f.name, pct: 0 }));
    setUploads((u) => [...u, ...jobs]);
    const done: number[] = [];
    for (let i = 0; i < list.length; i++) {
      const f = list[i]; const key = jobs[i].key;
      const fail = (msg: string) => setUploads((u) => u.map((x) => x.key === key ? { ...x, error: msg } : x));
      if (!TYPES.any.includes(f.type)) { fail(tt("النوع غير مسموح (JPG / PNG / WEBP / PDF)")); continue; }
      if (f.size > MAX_MB * 1024 * 1024) { fail(tt("أكبر من {0}MB", MAX_MB)); continue; }
      try {
        const m = await mediaApi.upload(scope, folderId, f, (pct) => setUploads((u) => u.map((x) => x.key === key ? { ...x, pct } : x)));
        if (TYPES[accept].includes(m.mime)) done.push(m.id);
      } catch (e) { fail((e as ApiError).message); }
    }
    await load(true);
    if (done.length) setSelected((s) => multiple ? [...new Set([...s, ...done])].slice(0, max) : [done[done.length - 1]]);
    setUploads((u) => u.filter((x) => x.error)); // finished ones disappear, failures stay visible
  }

  async function saveName(e?: FormEvent) {
    e?.preventDefault();
    e?.stopPropagation(); // React bubbles submit through portals: never reach the field's own form
    if (!naming) return;
    const name = naming.value.trim();
    if (!name) return;
    try {
      if (naming.kind === 'new') await mediaApi.createFolder(scope, name, folderId);
      else if (naming.kind === 'folder') await mediaApi.renameFolder(naming.id!, name);
      else await mediaApi.renameFile(naming.id!, name);
      setNaming(null);
      await load(true);
    } catch (err) { setError((err as ApiError).message); }
  }

  async function remove() {
    try {
      if (folderSel) {
        const f = data?.folders.find((x) => x.id === folderSel);
        if (!f || !window.confirm(tt("حذف المجلد «{0}»؟", f.name))) return;
        await mediaApi.deleteFolder(f.id);
      } else {
        if (!picked.length || !window.confirm(picked.length === 1 ? tt("حذف «{0}» من المكتبة؟ الحقول التي استخدمته تحتفظ بنسختها.", picked[0].name) : tt("حذف {0} ملفات من المكتبة؟", picked.length))) return;
        for (const f of picked) await mediaApi.deleteFile(f.id);
      }
      await load();
    } catch (e) { setError((e as ApiError).message); }
  }

  const canUpload = !!data?.can.upload;
  const canManage = !!data?.can.manage;
  const selCount = folderSel ? 1 : picked.length;

  return (
    <Dialog title={title} onClose={onClose} xl
      footer={
        <div className="mp__foot">
          <span className="muted" dir="auto">{selCount ? tt("محدد: {0}", folderSel ? data?.folders.find((f) => f.id === folderSel)?.name : picked.length === 1 ? picked[0].name : tt("{0} ملفات", picked.length)) : multiple ? tt("اختر حتى {0} ملفات", max) : tt("اختر ملفاً")}</span>
          {canManage && selCount === 1 && (
            <Button type="button" variant="secondary" onClick={() => setNaming(folderSel ? { kind: 'folder', id: folderSel, value: data?.folders.find((f) => f.id === folderSel)?.name ?? '' } : { kind: 'file', id: picked[0].id, value: picked[0].name.replace(/\.[a-z]+$/i, '') })}>{tt("إعادة تسمية")}</Button>
          )}
          {canManage && selCount > 0 && <Button type="button" variant="secondary" className="mp__danger" onClick={remove}>{tt("حذف")}</Button>}
          <Button type="button" onClick={() => choose()} disabled={!picked.length}>{tt("اختيار")}{picked.length > 1 ? ` (${picked.length})` : ''}</Button>
        </div>
      }>
      <div className="mp">
        <div className="mp__bar">
          <div className="seg mp__scope" role="radiogroup" aria-label={tt("المكتبة")}>
            <button type="button" role="radio" aria-checked={scope === 'branch'} className="seg__btn" onClick={() => { setScope('branch'); open(null); }}>{tt("ملفات الفرع")}</button>
            <button type="button" role="radio" aria-checked={scope === 'shared'} className="seg__btn" onClick={() => { setScope('shared'); open(null); }}>{tt("المكتبة المشتركة")}</button>
          </div>
          <input className="input mp__search" type="search" placeholder={tt("بحث في الأسماء…")} aria-label={tt("بحث في المجلدات والملفات")} value={search} onChange={(e) => setSearch(e.target.value)} />
        </div>

        <div className="mp__nav">
          <button type="button" className="btn btn--secondary btn--sm" onClick={back} disabled={!folderId || !!search} aria-label={tt("رجوع")}>{tt("→ رجوع")}</button>
          <nav className="mp__crumbs" aria-label={tt("المسار")}>
            <button type="button" className="linkbtn" onClick={() => open(null)}>{scope === 'shared' ? tt("المكتبة المشتركة") : tt("ملفات الفرع")}</button>
            {(data?.breadcrumb ?? []).map((b, i, all) => (
              <span key={b.id}> / {i === all.length - 1 ? <b dir="auto">{b.name}</b> : <button type="button" className="linkbtn" dir="auto" onClick={() => open(b.id)}>{b.name}</button>}</span>
            ))}
          </nav>
          <span className="mp__tools">
            {canUpload && <button type="button" className="btn btn--secondary btn--sm" onClick={() => setNaming({ kind: 'new', value: '' })}>{tt("＋ مجلد جديد")}</button>}
            {canUpload && <button type="button" className="btn btn--primary btn--sm" onClick={() => fileRef.current?.click()}>{tt("⬆ رفع ملفات")}</button>}
            <input ref={fileRef} type="file" hidden multiple accept={TYPES.any.join(',')} onChange={(e) => { const l = Array.from(e.target.files ?? []); e.target.value = ''; void uploadFiles(l); }} />
          </span>
        </div>

        {error && <Alert tone="error">{error}</Alert>}
        {uploads.length > 0 && (
          <ul className="mp__uploads" aria-live="polite">
            {uploads.map((u) => (
              <li key={u.key}>
                <span className="mp__uname">{u.name}</span>
                {u.error ? <span className="field__error">{u.error}</span> : <progress max={100} value={u.pct} aria-label={tt("رفع {0}", u.name)} />}
                {u.error && <button type="button" className="linkbtn" onClick={() => setUploads((x) => x.filter((y) => y.key !== u.key))}>{tt("إخفاء")}</button>}
              </li>
            ))}
          </ul>
        )}

        {loading && !data ? <p className="muted">{tt("جارٍ التحميل…")}</p> : (
          (data?.folders.length ?? 0) + files.length === 0 ? (
            <div className="mp__empty">
              <p>{search ? tt("لا توجد نتائج.") : tt("هذا المجلد فارغ.")}</p>
              {canUpload && !search && <button type="button" className="btn btn--primary" onClick={() => fileRef.current?.click()}>{tt("⬆ رفع ملفات هنا")}</button>}
            </div>
          ) : (
            <ul className={`mp__grid${loading ? ' is-loading' : ''}`} role="listbox" aria-multiselectable={multiple} aria-label={tt("المجلدات والملفات")}>
              {data?.folders.map((f) => <FolderTile key={`d${f.id}`} f={f} selected={folderSel === f.id} canManage={canManage}
                onOpen={() => open(f.id)} onSelect={() => { setSelected([]); setFolderSel((s) => s === f.id ? null : f.id); }} />)}
              {files.map((f) => {
                const ok = TYPES[accept].includes(f.mime);
                const on = selected.includes(f.id);
                return (
                  <li key={`f${f.id}`} role="option" aria-selected={on} aria-disabled={!ok}>
                    <button type="button" className={`mp__tile${on ? ' is-on' : ''}${ok ? '' : ' is-off'}`} disabled={!ok}
                      title={ok ? f.name : tt("هذا الحقل لا يقبل هذا النوع")} onClick={() => toggle(f)} onDoubleClick={() => ok && choose([f])}>
                      <span className="mp__thumb">{f.kind === 'image' && f.url ? <img src={f.url} alt="" loading="lazy" /> : <PdfIcon />}</span>
                      <span className="mp__name" dir="auto">{f.name}</span>
                      <span className="mp__meta" dir="ltr">{size(f.size)}</span>
                      {on && <span className="mp__check" aria-hidden="true">✓</span>}
                    </button>
                  </li>
                );
              })}
            </ul>
          )
        )}
        {!can('media.upload') && <p className="muted mp__hint">{tt("الرفع وإنشاء المجلدات يحتاج صلاحية «رفع الصور والملفات».")}</p>}
      </div>

      {naming && (
        <Dialog title={naming.kind === 'new' ? tt("مجلد جديد") : tt("إعادة تسمية")} onClose={() => setNaming(null)}
          footer={<Button type="button" block onClick={() => void saveName()} disabled={!naming.value.trim()}>{tt("حفظ")}</Button>}>
          <form onSubmit={saveName} noValidate>
            <TextField id="mp_name" label={tt("الاسم")} value={naming.value} onChange={(v) => setNaming({ ...naming, value: v })} required data-autofocus maxLength={60}
              hint={tt("بدون الرموز \\ / : * ? \" < > |")} />
          </form>
        </Dialog>
      )}
    </Dialog>
  );
}

function FolderTile({ f, selected, canManage, onOpen, onSelect }: { f: MediaFolderItem; selected: boolean; canManage: boolean; onOpen: () => void; onSelect: () => void }) {
  return (
    <li role="option" aria-selected={selected}>
      <div className={`mp__tile mp__tile--dir${selected ? ' is-on' : ''}`}>
        <button type="button" className="mp__open" onClick={onOpen} title={tt("فتح {0}", f.name)}>
          <span className="mp__thumb mp__folder">
            <FolderIcon />
            {f.thumbs.length > 0 && <span className="mp__peek">{f.thumbs.slice(0, 3).map((u) => <img key={u} src={u} alt="" loading="lazy" />)}</span>}
          </span>
          <span className="mp__name" dir="auto">{f.name}</span>
          <span className="mp__meta">{items(f.count)}{f.path ? ` · ${f.path}` : ''}</span>
        </button>
        {canManage && <button type="button" className="mp__more" aria-label={tt("تحديد {0}", f.name)} aria-pressed={selected} onClick={onSelect}>⋯</button>}
      </div>
    </li>
  );
}

/** Arabic count: فارغ / عنصر واحد / عنصران / 3–10 عناصر / 11+ عنصراً */
const items = (n: number) => (n === 0 ? tt("فارغ") : n === 1 ? tt("عنصر واحد") : n === 2 ? tt("عنصران") : n <= 10 ? tt("{0} عناصر", n) : tt("{0} عنصراً", n));

const size = (b: number) => (b >= 1048576 ? `${(b / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} KB`);

function FolderIcon() {
  return (
    <svg viewBox="0 0 64 52" aria-hidden="true" className="mp__ficon">
      <path d="M2 8a4 4 0 0 1 4-4h17l6 6h29a4 4 0 0 1 4 4v32a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4z" fill="#f3c55b" stroke="#0f1111" strokeWidth="2" />
      <path d="M2 18h60v28a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4z" fill="#ffd977" stroke="#0f1111" strokeWidth="2" />
    </svg>
  );
}

function PdfIcon() {
  return (
    <svg viewBox="0 0 48 60" aria-hidden="true" className="mp__ficon mp__pdf">
      <path d="M4 4h28l12 12v40H4z" fill="#fff" stroke="#0f1111" strokeWidth="2" />
      <path d="M32 4v12h12" fill="none" stroke="#0f1111" strokeWidth="2" />
      <rect x="8" y="34" width="32" height="14" rx="2" fill="#b12704" />
      <text x="24" y="45" textAnchor="middle" fontSize="10" fontWeight="700" fill="#fff" fontFamily="system-ui">PDF</text>
    </svg>
  );
}
