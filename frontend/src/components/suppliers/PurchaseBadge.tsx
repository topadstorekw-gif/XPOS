import { METHOD_LABELS } from '../../lib/paymentMethods';
import type { PurchaseRow } from '../../types/suppliers';
import { tt } from '../../i18n';

export const PAY_STATUS: Record<string, string> = { paid: tt("مدفوعة"), partial: tt("مدفوعة جزئياً"), credit: tt("آجلة") };
export const PAY_METHOD: Record<string, string> = METHOD_LABELS;

export function PurchaseBadge({ p }: { p: Pick<PurchaseRow, 'status' | 'payment_status' | 'due_date' | 'due_amount'> }) {
  if (p.status === 'cancelled') return <span className="badge badge--voided">{tt("ملغاة / مرتجعة")}</span>;
  const late = p.due_amount > 0 && p.due_date && new Date(p.due_date) < new Date(new Date().toDateString());
  return (
    <span className="pbadges">
      <span className={`badge badge--${p.payment_status === 'paid' ? 'paid' : p.payment_status === 'partial' ? 'partial' : 'unpaid'}`}>{PAY_STATUS[p.payment_status]}</span>
      {late && <span className="badge badge--unpaid">{tt("متأخرة")}</span>}
    </span>
  );
}
