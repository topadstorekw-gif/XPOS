import type { PurchaseRow } from '../../types/suppliers';

export const PAY_STATUS: Record<string, string> = { paid: 'مدفوعة', partial: 'مدفوعة جزئياً', credit: 'آجلة' };
export const PAY_METHOD: Record<string, string> = { cash: 'كاش', knet: 'كي نت', transfer: 'تحويل' };

export function PurchaseBadge({ p }: { p: Pick<PurchaseRow, 'status' | 'payment_status' | 'due_date' | 'due_amount'> }) {
  if (p.status === 'cancelled') return <span className="badge badge--voided">ملغاة / مرتجعة</span>;
  const late = p.due_amount > 0 && p.due_date && new Date(p.due_date) < new Date(new Date().toDateString());
  return (
    <span className="pbadges">
      <span className={`badge badge--${p.payment_status === 'paid' ? 'paid' : p.payment_status === 'partial' ? 'partial' : 'unpaid'}`}>{PAY_STATUS[p.payment_status]}</span>
      {late && <span className="badge badge--unpaid">متأخرة</span>}
    </span>
  );
}
