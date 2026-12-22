import { useEffect, useState, type FormEvent } from 'react';
import { requestEnvelope, type ApiError } from '../../api/client';
import { transfersApi } from '../../api/admin';
import type { BranchRow } from '../../types/admin';
import type { CatalogProduct } from '../../types/products';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { tt } from '../../i18n';
import { Icon } from '../ui/Icon';

interface Line { product: CatalogProduct; qty: string; available: { id: number; imei: string }[]; picked: string[] }

/** Send stock from one branch to another. Devices (IMEI) must be picked one by one. */
export function TransferDialog({ branches, fromId, onDone, onClose }: { branches: BranchRow[]; fromId?: number; onDone: (msg: string) => void; onClose: () => void }) {
  const [from, setFrom] = useState(String(fromId ?? branches[0]?.id ?? ''));
  const [to, setTo] = useState(String(branches.find((b) => b.id !== (fromId ?? branches[0]?.id) && b.is_active)?.id ?? ''));
  const [q, setQ] = useState('');
  const [hits, setHits] = useState<CatalogProduct[]>([]);
  const [lines, setLines] = useState<Line[]>([]);
  const [notes, setNotes] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => { setLines([]); }, [from]);
  useEffect(() => {
    const term = q.trim();
    if (!term || !from) { setHits([]); return; }
    const ac = new AbortController();
    const t = setTimeout(() => {
      requestEnvelope<CatalogProduct[]>(`/products?search=${encodeURIComponent(term)}&branch_id=${from}&stock=in&per_page=8`, { signal: ac.signal })
        .then((r) => setHits(r.data)).catch(() => {});
    }, 200);
    return () => { clearTimeout(t); ac.abort(); };
  }, [q, from]);

  async function add(p: CatalogProduct) {
    setQ(''); setHits([]);
    if (lines.some((l) => l.product.id === p.id)) return;
    const available = p.tracks_imei ? await transfersApi.imeis(p.id, Number(from)).catch(() => []) : [];
    // a searched IMEI is pre-selected
    const picked = available.filter((a) => a.imei === q.trim().toUpperCase()).map((a) => a.imei);
    setLines((ls) => [...ls, { product: p, qty: '1', available, picked }]);
  }
  const upd = (id: number, patch: Partial<Line>) => setLines((ls) => ls.map((l) => (l.product.id === id ? { ...l, ...patch } : l)));

  async function submit(e: FormEvent) {
    e.preventDefault();
    if (!to || to === from) return setError(tt("اختر فرعاً مستلماً مختلفاً"));
    if (!lines.length) return setError(tt("أضف منتجاً واحداً على الأقل"));
    const bad = lines.find((l) => (l.product.tracks_imei ? !l.picked.length : !(Number(l.qty) > 0) || Number(l.qty) > l.product.quantity));
    if (bad) return setError(bad.product.tracks_imei ? tt("اختر أرقام IMEI للمنتج {0} (إلزامي للأجهزة)", bad.product.name) : tt("كمية غير صحيحة للمنتج {0} (المتوفر {1})", bad.product.name, bad.product.quantity));
    setBusy(true);
    setError(null);
    try {
      const r = await transfersApi.create({
        from_branch_id: Number(from), to_branch_id: Number(to), notes: notes.trim() || undefined,
        items: lines.map((l) => (l.product.tracks_imei ? { product_id: l.product.id, imeis: l.picked } : { product_id: l.product.id, quantity: Number(l.qty) })),
      });
      onDone(tt("تم إرسال أمر النقل {0} — بانتظار استلام الفرع المستلم.", r.number));
    } catch (err) {
      setError((err as ApiError).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title={tt("نقل مخزون بين الفروع")} onClose={onClose} xl>
      <form className="form" onSubmit={submit} noValidate>
        {error && <Alert tone="error">{error}</Alert>}
        <div className="row2">
          <div className="field">
            <label className="field__label" htmlFor="t_from">{tt("من فرع (المرسل)")}</label>
            <select id="t_from" className="input" value={from} onChange={(e) => setFrom(e.target.value)}>
              {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select>
          </div>
          <div className="field">
            <label className="field__label" htmlFor="t_to">{tt("إلى فرع (المستلم)")}</label>
            <select id="t_to" className="input" value={to} onChange={(e) => setTo(e.target.value)}>
              <option value="">{tt("— اختر —")}</option>
              {branches.filter((b) => String(b.id) !== from).map((b) => <option key={b.id} value={b.id} disabled={!b.is_active}>{b.name}{b.is_active ? '' : tt(" (موقوف)")}</option>)}
            </select>
          </div>
        </div>
        <div className="psearch">
          <input className="input" type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={tt("ابحث بالاسم، الباركود أو IMEI في الفرع المرسل")} aria-label={tt("بحث عن منتج")} autoComplete="off" />
          {hits.length > 0 && (
            <ul className="psearch__hits">
              {hits.map((h) => <li key={h.id}><button type="button" onClick={() => add(h)}><b>{h.name}</b><small>{tt("متوفر:")} {h.quantity}{h.tracks_imei ? ' · IMEI' : ''}</small></button></li>)}
            </ul>
          )}
        </div>
        {lines.length > 0 && (
          <ul className="plines">
            {lines.map((l) => (
              <li key={l.product.id} className="pline">
                <div className="pline__head">
                  <div><b>{l.product.name}</b><small>{tt("المتوفر في المرسل:")} {l.product.quantity}</small></div>
                  <button type="button" className="btn btn--secondary btn--sm" onClick={() => setLines((ls) => ls.filter((x) => x !== l))}><Icon name="trash" size={18} />{tt("حذف")}</button>
                </div>
                {l.product.tracks_imei ? (
                  <fieldset className="pset">
                    <legend>{tt("أرقام IMEI المرسلة (إلزامي) — المختار:")} {l.picked.length}</legend>
                    {!l.available.length && <p className="muted">{tt("لا توجد أجهزة متاحة في هذا الفرع.")}</p>}
                    <div className="imeipick">
                      {l.available.map((a) => (
                        <label key={a.id} className="check">
                          <input type="checkbox" checked={l.picked.includes(a.imei)}
                            onChange={(e) => upd(l.product.id, { picked: e.target.checked ? [...l.picked, a.imei] : l.picked.filter((x) => x !== a.imei) })} />
                          <span className="mono" dir="ltr">{a.imei}</span>
                        </label>
                      ))}
                    </div>
                  </fieldset>
                ) : (
                  <div className="field" style={{ maxWidth: 200 }}>
                    <label className="field__label" htmlFor={`tq${l.product.id}`}>{tt("الكمية")}</label>
                    <input id={`tq${l.product.id}`} className="input input--ltr" inputMode="decimal" value={l.qty} onChange={(e) => upd(l.product.id, { qty: e.target.value })} />
                  </div>
                )}
              </li>
            ))}
          </ul>
        )}
        <div className="field">
          <label className="field__label" htmlFor="t_notes">{tt("ملاحظات")} <span className="field__opt">{tt("(اختياري)")}</span></label>
          <input id="t_notes" className="input" value={notes} onChange={(e) => setNotes(e.target.value)} />
        </div>
        <Button type="submit" block loading={busy} loadingText={tt("جارٍ الإرسال…")}>{tt("إرسال النقل")}</Button>
        <small className="muted">{tt("يُخصم المخزون من الفرع المرسل فوراً وتصبح الأجهزة «قيد النقل» حتى يستلمها الفرع المستلم أو يرفضها.")}</small>
      </form>
    </Dialog>
  );
}
