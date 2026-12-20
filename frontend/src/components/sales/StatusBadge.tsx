import type { SaleRow } from '../../types/sales';
import { tt } from '../../i18n';

const LABELS = { paid: tt("مدفوعة"), partial: tt("جزئية / مستحقة"), unpaid: tt("غير مدفوعة") } as const;

export function StatusBadge({ sale }: { sale: Pick<SaleRow, 'status' | 'payment_status'> }) {
  if (sale.status === 'voided') return <span className="badge badge--voided">{tt("ملغاة")}</span>;
  return <span className={`badge badge--${sale.payment_status}`}>{LABELS[sale.payment_status]}</span>;
}

export const SOURCE_LABELS = { pos: tt("نقطة البيع"), app: tt("التطبيق") } as const;
