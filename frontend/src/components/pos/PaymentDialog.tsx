import { useState } from 'react';
import type { ApiError } from '../../api/client';
import { round, type Money } from '../../auth/company';
import type { CheckoutPayload, CheckoutResult, Customer, PaymentMethod } from '../../types/pos';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { TextField } from '../ui/TextField';
import { tt } from '../../i18n';

type Mode = 'cash' | 'knet' | 'partial';

interface Props {
  money: Money;
  total: number;
  customer: Customer | null;
  canCredit: boolean;
  cashOpen: boolean;
  onOpenCash: () => void;
  onSubmit: (payments: CheckoutPayload['payments']) => Promise<CheckoutResult>;
  onPaid: (result: CheckoutResult) => void;
  onClose: () => void;
}

const num = (v: string) => (v.trim() === '' ? 0 : Number(v));

/** Cash / KNET / Partial (remainder goes on the customer's account, server-validated). */
export function PaymentDialog({ money, total, customer, canCredit, cashOpen, onOpenCash, onSubmit, onPaid, onClose }: Props) {
  const [mode, setMode] = useState<Mode>('cash');
  const [received, setReceived] = useState(total.toFixed(money.decimals));
  const [knetRef, setKnetRef] = useState('');
  const [pCash, setPCash] = useState('');
  const [pKnet, setPKnet] = useState('');
  const [error, setError] = useState<string>();
  const [apiError, setApiError] = useState<ApiError | null>(null);
  const [busy, setBusy] = useState(false);

  const change = round(num(received) - total, money.decimals);
  const partialPaid = round(num(pCash) + num(pKnet), money.decimals);
  const remainder = round(total - partialPaid, money.decimals);
  const quick = [...new Set([total, Math.ceil(total), Math.ceil(total / 5) * 5, Math.ceil(total / 10) * 10, Math.ceil(total / 20) * 20])]
    .filter((v) => v >= total).slice(0, 4);

  const needsCash = mode === 'cash' || (mode === 'partial' && num(pCash) > 0);

  async function confirm() {
    setError(undefined);
    setApiError(null);
    let payments: CheckoutPayload['payments'];

    if (mode === 'cash') {
      if (Number.isNaN(num(received)) || num(received) < total) return setError(tt("المبلغ المستلم أقل من الإجمالي"));
      payments = [{ method: 'cash', amount: num(received) }];
    } else if (mode === 'knet') {
      payments = [{ method: 'knet', amount: total, reference: knetRef.trim() || undefined }];
    } else {
      if (Number.isNaN(partialPaid) || num(pCash) < 0 || num(pKnet) < 0) return setError(tt("قيمة غير صحيحة"));
      if (remainder <= 0) return setError(tt("المبلغ المدفوع يغطي الإجمالي، اختر كاش أو كي نت"));
      if (!customer) return setError(tt("الدفع الجزئي يتطلب اختيار عميل لتسجيل المتبقي على حسابه"));
      payments = ([['cash', num(pCash)], ['knet', num(pKnet)]] as [PaymentMethod, number][])
        .filter(([, a]) => a > 0).map(([method, amount]) => ({ method, amount }));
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
      footer={<Button block className="btn--lg" loading={busy} loadingText={tt("جارٍ إصدار الفاتورة…")} onClick={confirm}
        disabled={mode === 'partial' && (!customer || !canCredit)}>{tt("تأكيد الدفع")}</Button>}>
      <div className="paytabs" role="radiogroup" aria-label={tt("طريقة الدفع")}>
        {([['cash', tt("كاش")], ['knet', tt("كي نت")], ['partial', tt("دفع جزئي")]] as [Mode, string][]).map(([m, label]) => (
          <button key={m} type="button" role="radio" aria-checked={mode === m} className="paytab"
            onClick={() => { setMode(m); setError(undefined); setApiError(null); }}>{label}</button>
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

      {mode === 'cash' && (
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
      )}

      {mode === 'knet' && (
        <>
          <div className="bigline"><span>{tt("المبلغ على جهاز كي نت")}</span><strong>{money.format(total)}</strong></div>
          <TextField id="knet_ref" label={tt("رقم العملية / التفويض")} value={knetRef} onChange={setKnetRef} optional ltr autoComplete="off" />
        </>
      )}

      {mode === 'partial' && (
        <>
          {!customer && <Alert tone="warning">{tt("الدفع الجزئي يتطلب اختيار عميل لتسجيل المتبقي على حسابه.")}</Alert>}
          {customer && !canCredit && <Alert tone="warning">{tt("ليس لديك صلاحية البيع الآجل.")}</Alert>}
          <div className="row2">
            <TextField id="p_cash" label={tt("كاش")} value={pCash} onChange={(v) => { setPCash(v); setError(undefined); }} ltr inputMode="decimal" autoComplete="off" />
            <TextField id="p_knet" label={tt("كي نت")} value={pKnet} onChange={(v) => { setPKnet(v); setError(undefined); }} ltr inputMode="decimal" autoComplete="off" />
          </div>
          {error && <span className="field__error" role="alert">{error}</span>}
          <dl className="totals">
            <dt>{tt("المدفوع الآن")}</dt><dd>{money.format(partialPaid || 0)}</dd>
            <dt className="totals__grand">{tt("المتبقي على")} {customer?.name ?? tt("العميل")}</dt>
            <dd className="totals__grand totals__disc">{money.format(Math.max(remainder, 0))}</dd>
          </dl>
        </>
      )}
      {mode !== 'cash' && mode !== 'partial' && error && <span className="field__error" role="alert">{error}</span>}
    </Dialog>
  );
}
