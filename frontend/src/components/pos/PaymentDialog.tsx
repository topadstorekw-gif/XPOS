import { useState } from 'react';
import type { ApiError } from '../../api/client';
import { round, type Money } from '../../auth/company';
import { CUSTOMER_METHODS, methodLabel, paymentRef, type PaymentMethod } from '../../lib/paymentMethods';
import type { CheckoutPayload, CheckoutResult, Customer } from '../../types/pos';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { TextField } from '../ui/TextField';
import { ReferenceField } from './MethodPicker';
import { SplitPayments, splitTotals, type SplitValue } from './SplitPayments';
import { tt } from '../../i18n';

type Mode = PaymentMethod | 'split';
const MODES: [Mode, string][] = [...CUSTOMER_METHODS.map((m): [Mode, string] => [m, methodLabel(m)]), ['split', tt("دفع مقسّم")]];

interface Props {
  money: Money;
  total: number;
  /** the method already chosen under the cart */
  initial?: Mode;
  customer: Customer | null;
  canCredit: boolean;
  cashOpen: boolean;
  onOpenCash: () => void;
  onSubmit: (payments: CheckoutPayload['payments']) => Promise<CheckoutResult>;
  onPaid: (result: CheckoutResult) => void;
  onClose: () => void;
}

const num = (v: string) => (v.trim() === '' ? 0 : Number(v));

/** One method for the whole total, or a split over several (a remainder goes on the customer's account, server-validated). */
export function PaymentDialog({ money, total, initial = 'cash', customer, canCredit, cashOpen, onOpenCash, onSubmit, onPaid, onClose }: Props) {
  const [mode, setMode] = useState<Mode>(initial);
  const [received, setReceived] = useState(total.toFixed(money.decimals));
  const [reference, setReference] = useState('');
  const [split, setSplit] = useState<SplitValue>({});
  const [error, setError] = useState<string>();
  const [apiError, setApiError] = useState<ApiError | null>(null);
  const [busy, setBusy] = useState(false);

  const change = round(num(received) - total, money.decimals);
  const s = splitTotals(split, total, money.decimals);
  const quick = [...new Set([total, Math.ceil(total), Math.ceil(total / 5) * 5, Math.ceil(total / 10) * 10, Math.ceil(total / 20) * 20])]
    .filter((v) => v >= total).slice(0, 4);

  const needsCash = mode === 'cash' || (mode === 'split' && s.cash > 0);
  const overText = tt("المبالغ غير النقدية أكبر من المطلوب ({0})", money.format(total));

  async function confirm() {
    setError(undefined);
    setApiError(null);
    let payments: CheckoutPayload['payments'];

    if (mode === 'cash') {
      if (Number.isNaN(num(received)) || num(received) < total) return setError(tt("المبلغ المستلم أقل من الإجمالي"));
      payments = [{ method: 'cash', amount: num(received) }];
    } else if (mode !== 'split') {
      payments = [{ method: mode, amount: total, reference: paymentRef(mode, reference) }];
    } else {
      if (!s.valid) return setError(tt("قيمة غير صحيحة"));
      if (s.over) return setError(overText);
      if (s.left > 0 && !customer) return setError(tt("الدفع الجزئي يتطلب اختيار عميل لتسجيل المتبقي على حسابه"));
      if (s.left > 0 && !canCredit) return setError(tt("ليس لديك صلاحية البيع الآجل"));
      payments = s.payments;
    }

    setBusy(true);
    try {
      onPaid(await onSubmit(payments));
    } catch (err) {
      setApiError(err as ApiError);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title={tt("الدفع · {0}", money.format(total))} onClose={onClose}
      footer={<>
        {mode === 'split' && ( // the running remainder stays in sight above the button while the list scrolls
          <div className="splitpay__foot">
            {(error || s.over) && <span className="field__error" role="alert">{error ?? overText}</span>}
            <dl className="totals">
              <dt>{tt("المدفوع الآن")}</dt><dd>{money.format(s.paid || 0)}</dd>
              {s.change > 0 && !s.over ? (
                <><dt className="totals__grand">{tt("الباقي للعميل")}</dt><dd className="totals__grand">{money.format(s.change)}</dd></>
              ) : (
                <><dt className="totals__grand">{s.left > 0 && customer ? <>{tt("المتبقي على")} {customer.name}</> : tt("المتبقي")}</dt>
                  <dd className={`totals__grand${s.left > 0 ? ' totals__disc' : ''}`}>{money.format(s.left || 0)}</dd></>
              )}
            </dl>
          </div>
        )}
        <Button block className="btn--lg" loading={busy} loadingText={tt("جارٍ إصدار الفاتورة…")} onClick={confirm}>{tt("تأكيد الدفع")}</Button>
      </>}>
      <div className="paytabs" role="radiogroup" aria-label={tt("طريقة الدفع")}>
        {MODES.map(([m, label]) => (
          <button key={m} type="button" role="radio" aria-checked={mode === m} className="paytab"
            onClick={() => { setMode(m); setReference(''); setError(undefined); setApiError(null); }}>{label}</button>
        ))}
      </div>

      {apiError && (
        <Alert tone="error">
          {apiError.message}
          {apiError.code === 'cash_session_required' && <> — <button type="button" className="linkbtn" onClick={onOpenCash}>{tt("فتح الصندوق")}</button></>}
        </Alert>
      )}
      {needsCash && !cashOpen && !apiError && (
        <Alert tone="warning">{tt("الصندوق مغلق.")} <button type="button" className="linkbtn" onClick={onOpenCash}>{tt("فتح الصندوق")}</button></Alert>
      )}

      {mode === 'cash' ? (
        <>
          <TextField id="received" label={tt("المبلغ المستلم")} value={received} onChange={(v) => { setReceived(v); setError(undefined); }}
            error={error} ltr inputMode="decimal" autoComplete="off" />
          <div className="chips">
            {quick.map((v) => (
              <button key={v} type="button" className="chip" onClick={() => setReceived(v.toFixed(money.decimals))}>{money.format(v)}</button>
            ))}
          </div>
          <div className={`bigline${change < 0 ? ' bigline--bad' : ''}`}>
            <span>{tt("الباقي للعميل")}</span><strong>{money.format(Math.max(change, 0))}</strong>
          </div>
        </>
      ) : mode !== 'split' ? (
        <>
          <div className="bigline">
            <span>{mode === 'knet' ? tt("المبلغ على جهاز كي نت") : tt("المبلغ المدفوع")}</span><strong>{money.format(total)}</strong>
          </div>
          {mode === 'link' && <span className="field__hint">{tt("سجّل الفاتورة بعد أن يدفع العميل الرابط؛ النظام يسجّل الدفعة فقط ولا يُنشئ روابط.")}</span>}
          <ReferenceField id="pay_ref" method={mode} value={reference} onChange={setReference} />
        </>
      ) : (
        <>
          <span className="field__hint">{tt("وزّع الإجمالي على أكثر من طريقة. إن بقي مبلغ يُسجَّل على حساب العميل.")}</span>
          <SplitPayments id="p" money={money} total={total} value={split} onChange={(v) => { setSplit(v); setError(undefined); }} />
        </>
      )}
    </Dialog>
  );
}
