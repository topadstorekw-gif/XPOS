import { useState, type FormEvent } from 'react';
import type { ApiError } from '../../api/client';
import { customersApi } from '../../api/customers';
import { round, type Money } from '../../auth/company';
import type { PaymentMethod } from '../../types/pos';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { TextField } from '../ui/TextField';

/** Receipt voucher: pay part or all of the due amount (allocated to open invoices, oldest first). */
export function CollectDialog({ customerId, name, balance, money, onDone, onClose }: {
  customerId: number; name: string; balance: number; money: Money; onDone: (msg: string) => void; onClose: () => void;
}) {
  const [amount, setAmount] = useState(balance.toFixed(money.decimals));
  const [method, setMethod] = useState<PaymentMethod>('cash');
  const [reference, setReference] = useState('');
  const [error, setError] = useState<string>();
  const [apiError, setApiError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const n = Number(amount);
  const after = round(balance - (Number.isFinite(n) ? n : 0), money.decimals);

  async function submit(e: FormEvent) {
    e.preventDefault();
    if (!(n > 0)) return setError('أدخل مبلغاً أكبر من صفر');
    if (n > balance + 0.0005) return setError(`المبلغ أكبر من المستحق (${money.format(balance)})`);
    setBusy(true);
    setApiError(null);
    try {
      const r = await customersApi.collect(customerId, { amount: n, method, reference: reference.trim() || undefined });
      onDone(`تم تسجيل سند القبض ${r.receipt.number} بمبلغ ${money.format(n)}. الرصيد الحالي ${money.format(r.customer_balance)}.`);
    } catch (err) {
      setApiError((err as ApiError).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title={`تحصيل دفعة — ${name}`} onClose={onClose}>
      <form className="form" onSubmit={submit} noValidate>
        {apiError && <Alert tone="error">{apiError}</Alert>}
        <div className="collect__due"><span>المستحق الحالي</span><b>{money.format(balance)}</b></div>
        <TextField id="rc_amount" label="المبلغ المحصّل" value={amount} onChange={(v) => { setAmount(v); setError(undefined); }} error={error} required ltr inputMode="decimal" data-autofocus />
        <div className="chips">
          <button type="button" className="chip" onClick={() => setAmount(balance.toFixed(money.decimals))}>كامل المستحق</button>
          <button type="button" className="chip" onClick={() => setAmount(round(balance / 2, money.decimals).toFixed(money.decimals))}>النصف</button>
        </div>
        <div className="field">
          <span className="field__label">طريقة الدفع</span>
          <div className="seg" role="radiogroup" aria-label="طريقة الدفع">
            <button type="button" role="radio" aria-checked={method === 'cash'} className="seg__btn" onClick={() => setMethod('cash')}>كاش</button>
            <button type="button" role="radio" aria-checked={method === 'knet'} className="seg__btn" onClick={() => setMethod('knet')}>كي نت</button>
          </div>
        </div>
        {method === 'knet' && <TextField id="rc_ref" label="رقم العملية" value={reference} onChange={setReference} optional ltr autoComplete="off" />}
        <dl className="totals">
          <dt className="totals__grand">الرصيد بعد التحصيل</dt><dd className="totals__grand">{money.format(Math.max(after, 0))}</dd>
        </dl>
        <Button type="submit" block loading={busy} loadingText="جارٍ التسجيل…">تسجيل الدفعة</Button>
      </form>
    </Dialog>
  );
}
