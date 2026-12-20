import type { ImeiTrace } from '../../types/products';
import { ImeiLabelButton } from './ImeiLabelButton';

export const IMEI_STATUS: Record<string, [string, string]> = {
  in_stock: ['في المخزون', 'badge--paid'], reserved_transfer: ['محجوز للنقل', 'badge--voided'], reserved_app: ['محجوز لطلب تطبيق', 'badge--voided'],
  sold: ['مباع', 'badge--partial'], returned_inspect: ['مرتجع تحت الفحص', 'badge--voided'], defective: ['معطوب', 'badge--unpaid'],
  returned_supplier: ['مرتجع للمورد', 'badge--unpaid'],
};
const EVENTS: Record<string, string> = {
  purchased: 'دخل بالشراء', sold: 'بيع', sale_voided: 'إلغاء البيع / مرتجع', sale_edited: 'تعديل فاتورة البيع', returned: 'مرتجع',
  transfer_out: 'نقل خارج', transfer_in: 'استلام نقل', transfer_rejected: 'رفض النقل', adjusted: 'تعديل حالة',
  returned_supplier: 'أُرجع للمورد', reserved_app: 'حُجز لطلب تطبيق', reservation_accepted: 'قُبل طلب التطبيق', reservation_rejected: 'رُفض طلب التطبيق',
};
const W_TYPE: Record<string, string> = { agent: 'وكيل', local: 'محلي', store: 'المتجر' };
export const fmtD = (s: string | null | undefined) => (s ? new Date(s).toLocaleDateString('en-GB') : '—');
const fmtDT = (s: string) => new Date(s).toLocaleString('en-GB', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false });

/** "Where did it come from" card for an IMEI search hit (+ optional full movement). */
export function ImeiSourceCard({ trace, onDetails }: { trace: ImeiTrace; onDetails?: () => void }) {
  const s = trace.summary;
  const [label, cls] = IMEI_STATUS[s.status] ?? [s.status, 'badge--voided'];
  return (
    <section className="isrc" aria-label="مصدر شراء الـ IMEI">
      <div className="isrc__head">
        <div>
          <span className="isrc__kicker">نتيجة IMEI</span>
          <b className="isrc__imei" dir="ltr">{trace.imei.imei}</b>
          {trace.imei.imei2 && <span className="isrc__imei2 mono" dir="ltr">IMEI2 {trace.imei.imei2}</span>}
          {trace.imei.serial && <span className="isrc__imei2 mono" dir="ltr">S/N {trace.imei.serial}</span>}
          <span className="muted">{trace.imei.product?.name}</span>
        </div>
        <span className={`badge ${cls}`}>{label}</span>
      </div>
      <div className="isrc__grid">
        <div className="isrc__box isrc__box--from">
          <h3>من وين اشتريناه</h3>
          <dl>
            <div><dt>فاتورة الشراء</dt><dd dir="ltr" className="mono">{s.came_from.purchase?.number ?? '—'}</dd></div>
            <div><dt>المورد</dt><dd>{s.came_from.supplier ?? '—'}</dd></div>
            <div><dt>الفرع</dt><dd>{s.came_from.branch ?? '—'}</dd></div>
            <div><dt>تاريخ الشراء</dt><dd dir="ltr">{fmtD(s.came_from.purchase?.invoice_date ?? s.came_from.date)}</dd></div>
          </dl>
        </div>
        <div className="isrc__box">
          <h3>وين راح</h3>
          {s.went_to ? (
            <dl>
              <div><dt>فاتورة البيع</dt><dd dir="ltr" className="mono">{s.went_to.sale?.number ?? '—'}</dd></div>
              <div><dt>العميل</dt><dd>{s.went_to.customer ? <>{s.went_to.customer.name} <span dir="ltr">{s.went_to.customer.phone}</span></> : 'عميل نقدي'}</dd></div>
              <div><dt>الفرع</dt><dd>{s.went_to.branch ?? '—'}</dd></div>
              <div><dt>تاريخ البيع</dt><dd dir="ltr">{fmtD(s.went_to.date)}</dd></div>
            </dl>
          ) : <p className="muted">لم يُبع — موجود في {s.current_branch?.name ?? '—'}.</p>}
          {s.last_return && <p className="isrc__ret">آخر مرتجع: <span dir="ltr">{fmtD(s.last_return.date)}</span>{s.last_return.reference && <> · <span dir="ltr">{s.last_return.reference}</span></>}{s.last_return.notes && ` — ${s.last_return.notes}`}</p>}
          {s.warranty && (
            <p className={`isrc__war${s.warranty.active ? ' is-on' : ''}`}>
              كفالة {W_TYPE[s.warranty.type]} {s.warranty.period} {s.warranty.unit === 'months' ? 'شهر' : 'يوم'}
              {s.warranty.until && <> — {s.warranty.active ? 'سارية حتى' : 'انتهت'} <span dir="ltr">{fmtD(s.warranty.until)}</span></>}
            </p>
          )}
        </div>
      </div>
      <div className="sact">
        <ImeiLabelButton by={{ ids: [trace.imei.id] }} />
        {onDetails && <button type="button" className="link-btn" onClick={onDetails}>عرض تفاصيل حركة الـ IMEI ({trace.history.length})</button>}
      </div>
    </section>
  );
}

export function ImeiTimeline({ trace }: { trace: ImeiTrace }) {
  return (
    <ol className="itl">
      {trace.history.map((h) => (
        <li key={h.id} className={`itl__item itl--${h.event}`}>
          <div className="itl__top"><b>{EVENTS[h.event] ?? h.event}</b><span dir="ltr" className="mono muted">{fmtDT(h.created_at)}</span></div>
          <div className="itl__meta">
            {h.reference?.number && <span dir="ltr" className="mono">{h.reference.number}</span>}
            {h.branch && <span>{h.branch.name}</span>}
            {h.from_branch && h.to_branch && <span>{h.from_branch.name} ← {h.to_branch.name}</span>}
            {h.customer && <span>العميل: {h.customer.name}</span>}
            {h.user && <span>بواسطة {h.user.name}</span>}
          </div>
          {h.notes && <p className="muted">{h.notes}</p>}
        </li>
      ))}
    </ol>
  );
}
