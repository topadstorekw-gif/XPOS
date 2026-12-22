import { useState, type FormEvent } from 'react';
import type { ApiError } from '../../api/client';
import { returnsApi } from '../../api/ops';
import type { WarrantyRow } from '../../types/ops';
import { Alert } from '../ui/Alert';
import { tt } from '../../i18n';
import { deviceCodes } from '../../lib/deviceCodes';
import { PageHint } from '../ui/PageHint';

const fmtD = (s: string | null | undefined) => (s ? new Date(s).toLocaleDateString('en-GB') : '—');
const PERIOD = (w: WarrantyRow['warranty']) => (w.period ? `${w.period} ${w.unit === 'months' ? tt("شهر") : tt("يوم")}` : '—');

/**
 * Quick warranty lookup without the paper invoice: customer phone, or IMEI1 / IMEI2 / serial (full or the last 4+ digits).
 * Purchase date, branch, cashier, warranty period and state (ساري / منتهي).
 */
export function WarrantyLookup({ autoFocus = true, hint = false }: { autoFocus?: boolean; hint?: boolean }) {
  const [q, setQ] = useState('');
  const [rows, setRows] = useState<WarrantyRow[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function search(e: FormEvent) {
    e.preventDefault();
    if (q.trim().length < 4) return setError(tt("اكتب رقم الهاتف أو آخر 4 أرقام على الأقل من IMEI / السيريال"));
    setBusy(true); setError(null);
    try { setRows(await returnsApi.warrantySearch(q.trim())); } catch (err) { setError((err as ApiError).message); setRows(null); } finally { setBusy(false); }
  }

  return (
    <section className="wq" aria-label={tt("استعلام الضمان")}>
      <form className="wq__form" onSubmit={search} role="search">
        <input className="input" value={q} onChange={(e) => setQ(e.target.value)} autoFocus={autoFocus} dir="auto" inputMode="text"
          placeholder={tt("رقم هاتف العميل أو IMEI / السيريال (أو آخر 4 أرقام)")} aria-label={tt("رقم الهاتف أو IMEI أو السيريال")} />
        <button type="submit" className="btn btn--primary" disabled={busy}>{busy ? tt("جارٍ البحث…") : tt("استعلام")}</button>
      </form>
      {error && <Alert tone="error">{error}</Alert>}
      {!rows && !error && hint && <PageHint icon="warranty">{tt("اكتب رقم هاتف العميل أو IMEI الجهاز، وتظهر لك مدة الكفالة وكم باقي منها وفاتورة الشراء.")}</PageHint>}
      {rows && rows.length === 0 && <p className="muted">{tt("لا توجد مشتريات مطابقة في فرعك.")}</p>}
      {rows && rows.length > 0 && (
        <ul className="wq__list">
          {rows.map((r) => {
            const w = r.warranty;
            const state = !w.has ? [tt("بدون ضمان"), 'wstate--none'] : r.returned ? [tt("مرتجع"), 'wstate--off'] : w.active ? [tt("ساري"), 'wstate--on'] : [tt("منتهي"), 'wstate--off'];
            return (
              <li key={r.id} className="wqc">
                <div className="wqc__head">
                  <div>
                    <b dir="auto">{r.product?.name ?? '—'}</b>{r.product?.condition === 'used' && <> <span className="badge badge--used">{tt("مستعمل")}</span></>}
                    {r.kind === 'repair' && <> <span className="badge badge--work">{tt("صيانة")}</span></>}
                    {r.imei && (
                      <div className="wqc__codes">
                        {deviceCodes(r.imei).map((c) => <span key={c.label}>{c.label} {c.value}</span>)}
                      </div>
                    )}
                  </div>
                  <span className={`wstate ${state[1]}`}>{state[0]}</span>
                </div>
                <dl>
                  <div><dt>{r.kind === 'repair' ? tt("تاريخ التسليم") : tt("تاريخ الشراء")}</dt><dd dir="ltr">{fmtD(r.purchased_at)}</dd></div>
                  {r.ticket && <div><dt>{tt("التذكرة")}</dt><dd className="mono" dir="ltr">{r.ticket.number}</dd></div>}
                  <div><dt>{tt("الفاتورة")}</dt><dd className="mono" dir="ltr">{r.invoice?.number ?? '—'}</dd></div>
                  <div><dt>{tt("الفرع")}</dt><dd>{r.branch ?? '—'}</dd></div>
                  <div><dt>{tt("الكاشير")}</dt><dd>{r.cashier ?? '—'}</dd></div>
                  {r.ticket && <div><dt>{tt("الفني")}</dt><dd>{r.ticket.technician ?? '—'}</dd></div>}
                  {r.ticket && <div><dt>{tt("العطل")}</dt><dd dir="auto">{r.ticket.issue}</dd></div>}
                  <div><dt>{tt("العميل")}</dt><dd>{r.customer ? <>{r.customer.name} <bdi>{r.customer.phone ?? ''}</bdi></> : tt("عميل نقدي")}</dd></div>
                  <div><dt>{tt("مدة الضمان")}</dt><dd>{PERIOD(w)}</dd></div>
                  <div><dt>{tt("ينتهي في")}</dt><dd dir="ltr">{fmtD(w.until)}</dd></div>
                  <div><dt>{tt("المتبقي")}</dt><dd>{w.has && w.active ? tt("{0} يوم", w.days_left) : '—'}</dd></div>
                </dl>
                {w.terms && <p className="wqc__terms">{tt("شروط الضمان:")} {w.terms}</p>}
              </li>
            );
          })}
        </ul>
      )}
    </section>
  );
}
