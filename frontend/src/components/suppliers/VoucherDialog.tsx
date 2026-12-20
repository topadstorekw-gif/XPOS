import { useState, type FormEvent } from 'react';
import type { ApiError } from '../../api/client';
import { suppliersApi } from '../../api/suppliers';
import { round, type Money } from '../../auth/company';
import type { PayMethod, SupplierRow } from '../../types/suppliers';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { TextField } from '../ui/TextField';
import { tt } from '../../i18n';

const METHODS: [PayMethod, string][] = [['cash', tt("كاش")], ['knet', tt("كي نت")], ['transfer', tt("تحويل بنكي")]];

/** Supplier balance in words: > 0 we owe · < 0 they owe us. */
export function balanceText(b: number, money: Money): string {
  if (Math.abs(b) < 0.0005) return tt("متوازن");
  return b > 0 ? tt("مطلوب منا {0}", money.format(b)) : tt("مطلوب منه {0}", money.format(-b));
}

/** pay = سند صرف (we pay the supplier) · receive = سند قبض (supplier refunds us). */
export function VoucherDialog({ supplier, direction, money, onDone, onClose }: {
  supplier: SupplierRow; direction: 'pay' | 'receive'; money: Money; onDone: (msg: string) => void; onClose: () => void;
}) {
  const max = direction === 'pay' ? supplier.payable : supplier.receivable;
  const [amount, setAmount] = useState(max > 0 ? max.toFixed(money.decimals) : '');
  const [method, setMethod] = useState<PayMethod>('cash');
  const [reference, setReference] = useState('');
  const [notes, setNotes] = useState('');
  const [error, setError] = useState<string>();
  const [apiError, setApiError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const n = Number(amount);
  const after = round(supplier.balance + (direction === 'pay' ? -1 : 1) * (Number.isFinite(n) ? n : 0), money.decimals);

  async function submit(e: FormEvent) {
    e.preventDefault();
    if (!(n > 0)) return setError(tt("أدخل مبلغاً أكبر من صفر"));
    if (direction === 'receive' && n > max + 0.0005) return setError(tt("المبلغ أكبر من المستحق لنا ({0})", money.format(max)));
    setBusy(true);
    setApiError(null);
    try {
      const r = await suppliersApi.voucher(supplier.id, { direction, amount: n, method, reference: reference.trim() || undefined, notes: notes.trim() || undefined });
      onDone(tt("تم تسجيل {0} {1} بمبلغ {2}.", direction === 'pay' ? tt("سند الصرف") : tt("سند القبض"), r.voucher.number, money.format(n)));
    } catch (err) {
      setApiError((err as ApiError).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title={`${direction === 'pay' ? tt("سند صرف — دفع للمورد") : tt("سند قبض — استرداد من المورد")}: ${supplier.name}`} onClose={onClose}>
      <form className="form" onSubmit={submit} noValidate>
        {apiError && <Alert tone="error">{apiError}</Alert>}
        <div className="collect__due"><span>{direction === 'pay' ? tt("المطلوب منا") : tt("المطلوب منه")}</span><b>{money.format(max)}</b></div>
        <TextField id="v_amount" label={tt("المبلغ")} value={amount} onChange={(v) => { setAmount(v); setError(undefined); }} error={error} required ltr inputMode="decimal" data-autofocus />
        <div className="field">
          <span className="field__label">{tt("طريقة الدفع")}</span>
          <div className="seg" role="radiogroup" aria-label={tt("طريقة الدفع")}>
            {METHODS.map(([k, l]) => <button key={k} type="button" role="radio" aria-checked={method === k} className="seg__btn" onClick={() => setMethod(k)}>{l}</button>)}
          </div>
          {method === 'cash' && <span className="field__hint">{tt("يُسجَّل على الصندوق المفتوح إن وُجد.")}</span>}
        </div>
        {method !== 'cash' && <TextField id="v_ref" label={tt("رقم العملية / المرجع")} value={reference} onChange={setReference} optional ltr autoComplete="off" />}
        <TextField id="v_notes" label={tt("ملاحظات")} value={notes} onChange={setNotes} optional autoComplete="off" />
        <dl className="totals">
          <dt className="totals__grand">{tt("الرصيد بعد السند")}</dt>
          <dd className="totals__grand">{balanceText(after, money)}</dd>
        </dl>
        <Button type="submit" block loading={busy} loadingText={tt("جارٍ التسجيل…")}>{direction === 'pay' ? tt("تسجيل سند الصرف") : tt("تسجيل سند القبض")}</Button>
      </form>
    </Dialog>
  );
}
