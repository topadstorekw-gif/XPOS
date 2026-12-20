import { useState, type FormEvent } from 'react';
import type { ApiError } from '../../api/client';
import { returnsApi } from '../../api/ops';
import type { WarrantyRow } from '../../types/ops';
import { Alert } from '../ui/Alert';

const fmtD = (s: string | null | undefined) => (s ? new Date(s).toLocaleDateString('en-GB') : '—');
const PERIOD = (w: WarrantyRow['warranty']) => (w.period ? `${w.period} ${w.unit === 'months' ? 'شهر' : 'يوم'}` : '—');

/**
 * Quick warranty lookup without the paper invoice: customer phone, or IMEI1 / IMEI2 / serial (full or the last 4+ digits).
 * Purchase date, branch, cashier, warranty period and state (ساري / منتهي).
 */
export function WarrantyLookup({ autoFocus = true }: { autoFocus?: boolean }) {
  const [q, setQ] = useState('');
  const [rows, setRows] = useState<WarrantyRow[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function search(e: FormEvent) {
    e.preventDefault();
    if (q.trim().length < 4) return setError('اكتب رقم الهاتف أو آخر 4 أرقام على الأقل من IMEI / السيريال');
    setBusy(true); setError(null);
    try { setRows(await returnsApi.warrantySearch(q.trim())); } catch (err) { setError((err as ApiError).message); setRows(null); } finally { setBusy(false); }
  }

  return (
    <section className="wq" aria-label="استعلام الضمان">
      <form className="wq__form" onSubmit={search} role="search">
        <input className="input" value={q} onChange={(e) => setQ(e.target.value)} autoFocus={autoFocus} dir="auto" inputMode="text"
          placeholder="رقم هاتف العميل أو IMEI / السيريال (أو آخر 4 أرقام)" aria-label="رقم الهاتف أو IMEI أو السيريال" />
        <button type="submit" className="btn btn--primary" disabled={busy}>{busy ? 'جارٍ البحث…' : 'استعلام'}</button>
      </form>
      {error && <Alert tone="error">{error}</Alert>}
      {rows && rows.length === 0 && <p className="muted">لا توجد مشتريات مطابقة في فرعك.</p>}
      {rows && rows.length > 0 && (
        <ul className="wq__list">
          {rows.map((r) => {
            const w = r.warranty;
            const state = !w.has ? ['بدون ضمان', 'wstate--none'] : r.returned ? ['مرتجع', 'wstate--off'] : w.active ? ['ساري', 'wstate--on'] : ['منتهي', 'wstate--off'];
            return (
              <li key={r.id} className="wqc">
                <div className="wqc__head">
                  <div>
                    <b dir="auto">{r.product?.name ?? '—'}</b>{r.product?.condition === 'used' && <> <span className="badge badge--used">مستعمل</span></>}
                    {r.imei && (
                      <div className="wqc__codes">
                        <span>IMEI1 {r.imei.imei}</span>
                        {r.imei.imei2 && <span>IMEI2 {r.imei.imei2}</span>}
                        {r.imei.serial && <span>S/N {r.imei.serial}</span>}
                      </div>
                    )}
                  </div>
                  <span className={`wstate ${state[1]}`}>{state[0]}</span>
                </div>
                <dl>
                  <div><dt>تاريخ الشراء</dt><dd dir="ltr">{fmtD(r.purchased_at)}</dd></div>
                  <div><dt>الفاتورة</dt><dd className="mono" dir="ltr">{r.invoice.number}</dd></div>
                  <div><dt>الفرع</dt><dd>{r.branch ?? '—'}</dd></div>
                  <div><dt>الكاشير</dt><dd>{r.cashier ?? '—'}</dd></div>
                  <div><dt>العميل</dt><dd>{r.customer ? <>{r.customer.name} <bdi>{r.customer.phone ?? ''}</bdi></> : 'عميل نقدي'}</dd></div>
                  <div><dt>مدة الضمان</dt><dd>{PERIOD(w)}</dd></div>
                  <div><dt>ينتهي في</dt><dd dir="ltr">{fmtD(w.until)}</dd></div>
                  <div><dt>المتبقي</dt><dd>{w.has && w.active ? `${w.days_left} يوم` : '—'}</dd></div>
                </dl>
              </li>
            );
          })}
        </ul>
      )}
    </section>
  );
}
