import type { SaleRow } from '../../types/sales';

const LABELS = { paid: 'مدفوعة', partial: 'جزئية / مستحقة', unpaid: 'غير مدفوعة' } as const;

export function StatusBadge({ sale }: { sale: Pick<SaleRow, 'status' | 'payment_status'> }) {
  if (sale.status === 'voided') return <span className="badge badge--voided">ملغاة</span>;
  return <span className={`badge badge--${sale.payment_status}`}>{LABELS[sale.payment_status]}</span>;
}

export const SOURCE_LABELS = { pos: 'نقطة البيع', app: 'التطبيق' } as const;
