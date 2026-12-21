import { round, type Money } from '../../auth/company';
import { CUSTOMER_METHODS, isElectronic, methodLabel, paymentRef, type PaymentMethod } from '../../lib/paymentMethods';
import { tt } from '../../i18n';

export type SplitValue = Partial<Record<PaymentMethod, { amount: string; reference: string }>>;

/** Totals of a split payment: change comes out of cash only, so electronic amounts may never exceed the total (over). */
export function splitTotals(value: SplitValue, total: number, decimals: number) {
  const rows = CUSTOMER_METHODS.map((method) => {
    const v = value[method];
    return { method, amount: round(Number(v?.amount.trim() || 0), decimals), reference: paymentRef(method, v?.reference ?? '') };
  });
  const sum = (list: typeof rows) => round(list.reduce((s, r) => s + r.amount, 0), decimals);
  const paid = sum(rows);
  return {
    valid: rows.every((r) => Number.isFinite(r.amount) && r.amount >= 0),
    cash: sum(rows.filter((r) => r.method === 'cash')),
    paid,
    over: sum(rows.filter((r) => isElectronic(r.method))) > total + 0.0005,
    left: round(Math.max(total - paid, 0), decimals),
    change: round(Math.max(paid - total, 0), decimals),
    payments: rows.filter((r) => r.amount > 0),
  };
}

/** One amount per method, a button that puts the remainder on it, and the reference of each electronic one used. */
export function SplitPayments({ id, money, total, value, onChange }: { id: string; money: Money; total: number; value: SplitValue; onChange: (v: SplitValue) => void }) {
  const { left, valid } = splitTotals(value, total, money.decimals);
  return (
    <ul className="splitpay">
      {CUSTOMER_METHODS.map((m) => {
        const row = value[m] ?? { amount: '', reference: '' };
        const label = methodLabel(m);
        const amount = Number(row.amount || 0);
        const set = (patch: Partial<typeof row>) => onChange({ ...value, [m]: { ...row, ...patch } });
        return (
          <li key={m} className="splitpay__row">
            <label className="splitpay__label" htmlFor={`${id}_${m}`}>{label}</label>
            <input id={`${id}_${m}`} className="input input--ltr" inputMode="decimal" autoComplete="off" value={row.amount} aria-invalid={!(amount >= 0) || undefined}
              onChange={(e) => set({ amount: e.target.value })} />
            <button type="button" className="splitpay__rest" disabled={!valid || left <= 0} aria-label={tt("ضع المتبقي على {0}", label)}
              onClick={() => set({ amount: round(amount + left, money.decimals).toFixed(money.decimals) })}>{tt("المتبقي")}</button>
            {isElectronic(m) && amount > 0 && (
              <input className="input input--ltr splitpay__ref" autoComplete="off" maxLength={100} value={row.reference}
                placeholder={tt("رقم العملية (اختياري)")} aria-label={`${label} — ${tt("رقم العملية (اختياري)")}`} onChange={(e) => set({ reference: e.target.value })} />
            )}
          </li>
        );
      })}
    </ul>
  );
}
