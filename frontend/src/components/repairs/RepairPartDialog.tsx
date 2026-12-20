import { useEffect, useState } from 'react';
import { requestEnvelope, type ApiError } from '../../api/client';
import { repairsApi } from '../../api/repairs';
import type { Money } from '../../auth/company';
import { can } from '../../auth/RequireAuth';
import type { CatalogProduct } from '../../types/products';
import type { OverrideLine } from '../../types/pos';
import type { RepairTicket } from '../../types/repairs';
import { OverrideDialog } from '../pos/OverrideDialog';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { GRADE } from './labels';
import { tt } from '../../i18n';

/**
 * Add a spare part to the ticket: search by name / model / barcode, quantity, price.
 * The quantity is reserved at once (the POS cannot sell it). Below cost → manager approval.
 */
export function RepairPartDialog({ money, ticket, model, onSaved, onClose }: {
  money: Money; ticket: RepairTicket; model: string; onSaved: (t: RepairTicket) => void; onClose: () => void;
}) {
  const [search, setSearch] = useState(model);
  const [rows, setRows] = useState<CatalogProduct[] | null>(null);
  const [pick, setPick] = useState<CatalogProduct | null>(null);
  const [qty, setQty] = useState('1');
  const [price, setPrice] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [ask, setAsk] = useState<{ lines: OverrideLine[]; resolve: (t: string | null) => void } | null>(null);
  const canPrice = can('repairs.price');

  useEffect(() => {
    const ac = new AbortController();
    const t = setTimeout(() => {
      const p = new URLSearchParams({ repair: '1', active_only: '1', per_page: '30', branch_id: String(ticket.branch?.id ?? '') });
      if (search.trim()) p.set('search', search.trim());
      requestEnvelope<CatalogProduct[]>(`/products?${p}`, { signal: ac.signal })
        .then((e) => { setRows(e.data); setError(null); })
        .catch((e) => (e as Error).name !== 'AbortError' && setError((e as ApiError).message));
    }, 250);
    return () => { clearTimeout(t); ac.abort(); };
  }, [search, ticket.branch?.id]);

  function choose(p: CatalogProduct) {
    setPick(p);
    setPrice(String(p.price));
    setQty('1');
  }

  async function add() {
    if (!pick) return;
    const quantity = Number(qty);
    if (!(quantity > 0)) { setError(tt("الكمية يجب أن تكون أكبر من صفر")); return; }
    const body = { product_id: pick.id, quantity, ...(canPrice && price !== '' && Number(price) !== pick.price ? { unit_price: Number(price) } : {}) };
    setBusy(true);
    setError(null);
    try {
      try {
        onSaved(await repairsApi.addPart(ticket.id, body));
      } catch (e) {
        const err = e as ApiError;
        if (err.code !== 'manager_override_required') throw err;
        const token = await new Promise<string | null>((resolve) => setAsk({ lines: (err.context?.lines ?? []) as OverrideLine[], resolve }));
        setAsk(null);
        if (!token) throw err;
        onSaved(await repairsApi.addPart(ticket.id, { ...body, override_token: token }));
      }
    } catch (e) {
      setError((e as ApiError).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title={tt("إضافة قطعة غيار — {0}", ticket.number)} onClose={onClose} wide
      footer={pick ? <Button block loading={busy} loadingText={tt("جارٍ الحجز…")} onClick={add}>{tt("حجز القطعة للتذكرة")}</Button> : undefined}>
      <div className="form">
        <input className="input" type="search" value={search} onChange={(e) => { setSearch(e.target.value); setPick(null); }} dir="auto" autoFocus
          placeholder={tt("ابحث باسم القطعة أو الموديل أو الباركود")} aria-label={tt("بحث قطع الغيار")} />
        {error && <Alert tone="error">{error}</Alert>}
        {!pick && (rows === null ? <p className="muted">{tt("جارٍ التحميل…")}</p> : rows.length === 0 ? <p className="muted">{tt("لا توجد قطع مطابقة")}</p> : (
          <ul className="rparts__pick">
            {rows.map((p) => {
              const avail = p.available ?? p.quantity;
              return (
                <li key={p.id}>
                  <button type="button" disabled={avail <= 0} onClick={() => choose(p)}>
                    <b dir="auto">{p.name}</b>
                    <small>{[p.part_grade && GRADE[p.part_grade], p.compatible_models, p.sku].filter(Boolean).join(' · ')}</small>
                    <span>{money.format(p.price)} · {avail > 0 ? tt("متاح {0}", avail) : tt("غير متوفر")}{p.reserved ? tt(" · محجوز {0}", p.reserved) : ''}</span>
                  </button>
                </li>
              );
            })}
          </ul>
        ))}
        {pick && (
          <div className="rparts__form">
            <p><b dir="auto">{pick.name}</b> <button type="button" className="link-btn" onClick={() => setPick(null)}>{tt("تغيير")}</button></p>
            <div className="uform__grid">
              <div className="field">
                <label className="field__label" htmlFor="rp_qty">{tt("الكمية")}</label>
                <input id="rp_qty" className="input input--ltr" inputMode="decimal" value={qty} onChange={(e) => setQty(e.target.value)} />
                <small className="muted">{tt("المتاح {0}", pick.available ?? pick.quantity)}</small>
              </div>
              <div className="field">
                <label className="field__label" htmlFor="rp_price">{tt("سعر القطعة ({0})", money.currency)}</label>
                <input id="rp_price" className="input input--ltr" inputMode="decimal" value={price} onChange={(e) => setPrice(e.target.value)} disabled={!canPrice} />
                {pick.technician_price != null && <small className="muted">{tt("سعر الفني / الجملة {0}", money.format(pick.technician_price))}</small>}
              </div>
            </div>
          </div>
        )}
      </div>
      {ask && <OverrideDialog money={money} lines={ask.lines} onApproved={(t) => ask.resolve(t)} onClose={() => ask.resolve(null)} />}
    </Dialog>
  );
}
