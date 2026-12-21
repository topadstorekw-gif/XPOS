import type { ImeiTrace } from '../../types/products';
import { ImeiLabelButton } from './ImeiLabelButton';
import { tt, arrow } from '../../i18n';
import { serialOnly } from '../../lib/deviceCodes';

export const IMEI_STATUS: Record<string, [string, string]> = {
  in_stock: [tt("في المخزون"), 'badge--paid'], reserved_transfer: [tt("محجوز للنقل"), 'badge--voided'], reserved_app: [tt("محجوز لطلب تطبيق"), 'badge--voided'],
  sold: [tt("مباع"), 'badge--partial'], returned_inspect: [tt("مرتجع تحت الفحص"), 'badge--voided'], defective: [tt("معطوب"), 'badge--unpaid'],
  returned_supplier: [tt("مرتجع للمورد"), 'badge--unpaid'], lost: [tt("مفقود في الجرد"), 'badge--unpaid'],
};
const EVENTS: Record<string, string> = {
  purchased: tt("دخل بالشراء"), sold: tt("بيع"), sale_voided: tt("إلغاء البيع / مرتجع"), sale_edited: tt("تعديل فاتورة البيع"), returned: tt("مرتجع"),
  transfer_out: tt("نقل خارج"), transfer_in: tt("استلام نقل"), transfer_rejected: tt("رفض النقل"), adjusted: tt("تعديل حالة"),
  returned_supplier: tt("أُرجع للمورد"), reserved_app: tt("حُجز لطلب تطبيق"), reservation_accepted: tt("قُبل طلب التطبيق"), reservation_rejected: tt("رُفض طلب التطبيق"),
  stocktake_lost: tt("سُجّل مفقوداً في الجرد"),
};
const W_TYPE: Record<string, string> = { agent: tt("وكيل"), local: tt("محلي"), store: tt("المتجر") };
export const fmtD = (s: string | null | undefined) => (s ? new Date(s).toLocaleDateString('en-GB') : '—');
const fmtDT = (s: string) => new Date(s).toLocaleString('en-GB', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false });

/** "Where did it come from" card for an IMEI search hit (+ optional full movement). */
export function ImeiSourceCard({ trace, onDetails }: { trace: ImeiTrace; onDetails?: () => void }) {
  const s = trace.summary;
  const [label, cls] = IMEI_STATUS[s.status] ?? [s.status, 'badge--voided'];
  const snOnly = serialOnly(trace.imei); // serial-only device: its number is the serial — label it once as S/N
  return (
    <section className="isrc" aria-label={tt("مصدر شراء الـ IMEI")}>
      <div className="isrc__head">
        <div>
          <span className="isrc__kicker">{tt("نتيجة IMEI")}</span>
          <b className="isrc__imei" dir="ltr">{snOnly && <small>S/N </small>}{trace.imei.imei}</b>
          {trace.imei.imei2 && <span className="isrc__imei2 mono" dir="ltr">IMEI2 {trace.imei.imei2}</span>}
          {trace.imei.serial && !snOnly && <span className="isrc__imei2 mono" dir="ltr">S/N {trace.imei.serial}</span>}
          <span className="muted">{trace.imei.product?.name}</span>
        </div>
        <span className={`badge ${cls}`}>{label}</span>
      </div>
      <div className="isrc__grid">
        <div className="isrc__box isrc__box--from">
          <h3>{tt("من وين اشتريناه")}</h3>
          <dl>
            <div><dt>{tt("فاتورة الشراء")}</dt><dd dir="ltr" className="mono">{s.came_from.purchase?.number ?? '—'}</dd></div>
            <div><dt>{tt("المورد")}</dt><dd>{s.came_from.supplier ?? '—'}</dd></div>
            <div><dt>{tt("الفرع")}</dt><dd>{s.came_from.branch ?? '—'}</dd></div>
            <div><dt>{tt("تاريخ الشراء")}</dt><dd dir="ltr">{fmtD(s.came_from.purchase?.invoice_date ?? s.came_from.date)}</dd></div>
          </dl>
        </div>
        <div className="isrc__box">
          <h3>{tt("وين راح")}</h3>
          {s.went_to ? (
            <dl>
              <div><dt>{tt("فاتورة البيع")}</dt><dd dir="ltr" className="mono">{s.went_to.sale?.number ?? '—'}</dd></div>
              <div><dt>{tt("العميل")}</dt><dd>{s.went_to.customer ? <>{s.went_to.customer.name} <span dir="ltr">{s.went_to.customer.phone}</span></> : tt("عميل نقدي")}</dd></div>
              <div><dt>{tt("الفرع")}</dt><dd>{s.went_to.branch ?? '—'}</dd></div>
              <div><dt>{tt("تاريخ البيع")}</dt><dd dir="ltr">{fmtD(s.went_to.date)}</dd></div>
            </dl>
          ) : <p className="muted">{s.status === 'lost' ? tt("لم يُبع — مفقود في جرد") : tt("لم يُبع — موجود في")} {s.current_branch?.name ?? '—'}.</p>}
          {s.last_return && <p className="isrc__ret">{tt("آخر مرتجع:")} <span dir="ltr">{fmtD(s.last_return.date)}</span>{s.last_return.reference && <> · <span dir="ltr">{s.last_return.reference}</span></>}{s.last_return.notes && ` — ${s.last_return.notes}`}</p>}
          {s.warranty && (
            <p className={`isrc__war${s.warranty.active ? ' is-on' : ''}`}>
              {tt("كفالة")} {W_TYPE[s.warranty.type]} {s.warranty.period} {s.warranty.unit === 'months' ? tt("شهر") : tt("يوم")}
              {s.warranty.until && <> — {s.warranty.active ? tt("سارية حتى") : tt("انتهت")} <span dir="ltr">{fmtD(s.warranty.until)}</span></>}
            </p>
          )}
        </div>
      </div>
      <div className="sact">
        <ImeiLabelButton by={{ ids: [trace.imei.id] }} />
        {onDetails && <button type="button" className="link-btn" onClick={onDetails}>{tt("عرض تفاصيل حركة الـ IMEI (")}{trace.history.length})</button>}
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
            {h.from_branch && h.to_branch && <span>{h.from_branch.name} {arrow} {h.to_branch.name}</span>}
            {h.customer && <span>{tt("العميل:")} {h.customer.name}</span>}
            {h.user && <span>{tt("بواسطة")} {h.user.name}</span>}
          </div>
          {h.notes && <p className="muted">{h.notes}</p>}
        </li>
      ))}
    </ol>
  );
}
