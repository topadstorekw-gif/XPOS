import { useState } from 'react';
import type { ApiError } from '../../api/client';
import { round, type Money } from '../../auth/company';
import type { CheckoutPayload, CheckoutResult, Customer, PaymentMethod } from '../../types/pos';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { TextField } from '../ui/TextField';

type Mode = 'cash' | 'knet' | 'partial';

interface Props {
  money: Money;
  total: number;
  customer: Customer | null;
  canCredit: boolean;
  cashOpen: boolean;
  onOpenCash: () => void;
  onSubmit: (payments: CheckoutPayload['payments']) => Promise<CheckoutResult>;
  onDone: () => void;
  onClose: () => void;
}

const num = (v: string) => (v.trim() === '' ? 0 : Number(v));

/** Cash / KNET / Partial (remainder goes on the customer's account, server-validated). */
export function PaymentDialog({ money, total, customer, canCredit, cashOpen, onOpenCash, onSubmit, onDone, onClose }: Props) {
  const [mode, setMode] = useState<Mode>('cash');
  const [received, setReceived] = useState(total.toFixed(money.decimals));
  const [knetRef, setKnetRef] = useState('');
  const [pCash, setPCash] = useState('');
  const [pKnet, setPKnet] = useState('');
  const [error, setError] = useState<string>();
  const [apiError, setApiError] = useState<ApiError | null>(null);
  const [busy, setBusy] = useState(false);
  const [result, setResult] = useState<CheckoutResult | null>(null);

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
      if (Number.isNaN(num(received)) || num(received) < total) return setError('المبلغ المستلم أقل من الإجمالي');
      payments = [{ method: 'cash', amount: num(received) }];
    } else if (mode === 'knet') {
      payments = [{ method: 'knet', amount: total, reference: knetRef.trim() || undefined }];
    } else {
      if (Number.isNaN(partialPaid) || num(pCash) < 0 || num(pKnet) < 0) return setError('قيمة غير صحيحة');
      if (remainder <= 0) return setError('المبلغ المدفوع يغطي الإجمالي، اختر كاش أو كي نت');
      if (!customer) return setError('الدفع الجزئي يتطلب اختيار عميل لتسجيل المتبقي على حسابه');
      payments = ([['cash', num(pCash)], ['knet', num(pKnet)]] as [PaymentMethod, number][])
        .filter(([, a]) => a > 0).map(([method, amount]) => ({ method, amount }));
    }

    setBusy(true);
    try {
      setResult(await onSubmit(payments));
    } catch (err) {
      setApiError(err as ApiError);
    } finally {
      setBusy(false);
    }
  }

  if (result) {
    const inv = result.invoice;
    return (
      <Dialog title="تم إصدار الفاتورة" onClose={onDone}
        footer={<Button block onClick={onDone}>طلب جديد</Button>}>
        <div className="done">
          <span className="done__icon" aria-hidden="true">✓</span>
          <dl className="session">
            <dt>رقم الفاتورة</dt><dd dir="ltr">{inv.number}</dd>
            <dt>الإجمالي</dt><dd>{money.format(inv.total)}</dd>
            <dt>المدفوع</dt><dd>{money.format(inv.paid_amount)}</dd>
            {inv.due_amount > 0 && <><dt>على حساب العميل</dt><dd className="totals__disc">{money.format(inv.due_amount)}</dd></>}
            {result.change_due > 0 && <><dt>الباقي للعميل</dt><dd className="done__change">{money.format(result.change_due)}</dd></>}
          </dl>
        </div>
      </Dialog>
    );
  }

  return (
    <Dialog title={`الدفع · ${money.format(total)}`} onClose={onClose}
      footer={<Button block className="btn--lg" loading={busy} loadingText="جارٍ إصدار الفاتورة…" onClick={confirm}
        disabled={mode === 'partial' && (!customer || !canCredit)}>تأكيد الدفع</Button>}>
      <div className="paytabs" role="radiogroup" aria-label="طريقة الدفع">
        {([['cash', 'كاش'], ['knet', 'كي نت'], ['partial', 'دفع جزئي']] as [Mode, string][]).map(([m, label]) => (
          <button key={m} type="button" role="radio" aria-checked={mode === m} className="paytab"
            onClick={() => { setMode(m); setError(undefined); setApiError(null); }}>{label}</button>
        ))}
      </div>

      {apiError && (
        <Alert tone="error">
          {apiError.message}
          {apiError.code === 'cash_session_required' && <> — <button type="button" className="linkbtn" onClick={onOpenCash}>فتح الصندوق</button></>}
        </Alert>
      )}
      {needsCash && !cashOpen && !apiError && (
        <Alert tone="warning">الصندوق مغلق. <button type="button" className="linkbtn" onClick={onOpenCash}>فتح الصندوق</button></Alert>
      )}

      {mode === 'cash' && (
        <>
          <TextField id="received" label="المبلغ المستلم" value={received} onChange={(v) => { setReceived(v); setError(undefined); }}
            error={error} ltr inputMode="decimal" autoComplete="off" />
          <div className="chips">
            {quick.map((v) => (
              <button key={v} type="button" className="chip" onClick={() => setReceived(v.toFixed(money.decimals))}>{money.format(v)}</button>
            ))}
          </div>
          <div className={`bigline${change < 0 ? ' bigline--bad' : ''}`}>
            <span>الباقي للعميل</span><strong>{money.format(Math.max(change, 0))}</strong>
          </div>
        </>
      )}

      {mode === 'knet' && (
        <>
          <div className="bigline"><span>المبلغ على جهاز كي نت</span><strong>{money.format(total)}</strong></div>
          <TextField id="knet_ref" label="رقم العملية / التفويض" value={knetRef} onChange={setKnetRef} optional ltr autoComplete="off" />
        </>
      )}

      {mode === 'partial' && (
        <>
          {!customer && <Alert tone="warning">الدفع الجزئي يتطلب اختيار عميل لتسجيل المتبقي على حسابه.</Alert>}
          {customer && !canCredit && <Alert tone="warning">ليس لديك صلاحية البيع الآجل.</Alert>}
          <div className="row2">
            <TextField id="p_cash" label="كاش" value={pCash} onChange={(v) => { setPCash(v); setError(undefined); }} ltr inputMode="decimal" autoComplete="off" />
            <TextField id="p_knet" label="كي نت" value={pKnet} onChange={(v) => { setPKnet(v); setError(undefined); }} ltr inputMode="decimal" autoComplete="off" />
          </div>
          {error && <span className="field__error" role="alert">{error}</span>}
          <dl className="totals">
            <dt>المدفوع الآن</dt><dd>{money.format(partialPaid || 0)}</dd>
            <dt className="totals__grand">المتبقي على {customer?.name ?? 'العميل'}</dt>
            <dd className="totals__grand totals__disc">{money.format(Math.max(remainder, 0))}</dd>
          </dl>
        </>
      )}
      {mode !== 'cash' && mode !== 'partial' && error && <span className="field__error" role="alert">{error}</span>}
    </Dialog>
  );
}
