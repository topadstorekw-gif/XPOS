import { tt } from '../i18n';

/**
 * Payment methods: the one list and labels the web uses (the backend's: config/xpos.php + App\Models\Payment::labels()).
 * Only cash enters the drawer; every other method is electronic and may carry a reference.
 * link = the customer paid through a payment link: recorded only, XPOS does not create links.
 */
export const CUSTOMER_METHODS = ['cash', 'knet', 'transfer', 'wamd', 'link'] as const; // sales, receipts, repair deposits
export const PAYOUT_METHODS = ['cash', 'knet', 'transfer', 'wamd'] as const; // suppliers, purchases, expenses, used devices
export const REFUND_METHODS = [...CUSTOMER_METHODS, 'credit'] as const; // sales returns

export type PaymentMethod = (typeof CUSTOMER_METHODS)[number];
export type PayoutMethod = (typeof PAYOUT_METHODS)[number];
export type RefundMethod = (typeof REFUND_METHODS)[number];

export const METHOD_LABELS: Record<RefundMethod, string> = {
  cash: tt("كاش"), knet: tt("كي نت"), transfer: tt("تحويل بنكي"), wamd: tt("ومض"), link: tt("رابط دفع"), credit: tt("رصيد للعميل"),
};

/** Label of a stored method (the code itself when it is unknown). */
export const methodLabel = (m: string): string => METHOD_LABELS[m as RefundMethod] ?? m;

export const isElectronic = (m: string): boolean => m !== 'cash' && (CUSTOMER_METHODS as readonly string[]).includes(m);

/** The reference to send with a payment: electronic methods only, nothing when left empty. */
export const paymentRef = (m: string, reference: string): string | undefined => (isElectronic(m) && reference.trim() ? reference.trim() : undefined);

/**
 * The payments an invoice holds now. An edit keeps the old rows and adds negative ones (REFUND) before the new payments,
 * so each negative amount is taken off the earlier payments of the same method, oldest first.
 */
export function currentPayments<P extends { id: number; method: string; amount: number }>(rows: P[]): P[] {
  const live: P[] = [];
  for (const row of [...rows].sort((a, b) => a.id - b.id)) {
    const amount = Number(row.amount);
    if (amount >= 0) { live.push({ ...row, amount }); continue; }
    let left = -amount;
    for (const p of live) {
      if (p.method !== row.method || left <= 0) continue;
      const cut = Math.min(p.amount, left);
      p.amount -= cut;
      left -= cut;
    }
  }
  return live.filter((p) => p.amount > 0.0005);
}
