import { useMemo, useState } from 'react';
import { newKey, type ApiError } from '../../api/client';
import { repairsApi } from '../../api/repairs';
import { round, type Money } from '../../auth/company';
import { can } from '../../auth/RequireAuth';
import type { RepairTicket } from '../../types/repairs';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { DEFAULT_TERMS, WARRANTY_CHOICES } from './labels';
import { tt } from '../../i18n';

/**
 * التسليم والتحصيل: one final repair invoice = consumed parts + labor − discount, the deposit first, then cash / KNET;
 * the rest on the customer's account (permission). Optional warranty (none / 7 / 14 days / 1 / 3 months / custom) + terms.
 */
export function RepairDeliverDialog({ money, ticket, cashOpen, onDone, onClose }: {
  money: Money; ticket: RepairTicket; cashOpen: boolean | null; onDone: (t: RepairTicket) => void; onClose: () => void;
}) {
  const t = ticket.totals;
  const due = round(Math.max(t.total - t.deposit, 0), money.decimals);
  const [cash, setCash] = useState(String(due || ''));
  const [knet, setKnet] = useState('');
  const [choice, setChoice] = useState<number | null>(30);
  const [custom, setCustom] = useState('');
  const [terms, setTerms] = useState(DEFAULT_TERMS);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const key = useMemo(() => newKey(), []); // one delivery = one key (a retry never issues a second invoice)

  const paid = round(Number(cash || 0) + Number(knet || 0), money.decimals);
  const change = round(Math.max(paid - due, 0), money.decimals);
  const left = round(Math.max(due - paid, 0), money.decimals);
  const days = choice === -1 ? Number(custom || 0) : choice;

  async function submit() {
    setError(null);
    if (Number(cash || 0) > 0 && cashOpen === false) { setError(tt("افتح الوردية للتحصيل نقداً، أو اختر كي نت")); return; }
    if (left > 0 && !ticket.customer_id) { setError(tt("المتبقي آجل يحتاج عميلاً مسجلاً؛ حصّل المبلغ كاملاً")); return; }
    if (left > 0 && !can('sales.credit')) { setError(tt("ليس لديك صلاحية البيع الآجل")); return; }
    if (choice === -1 && !(days && days > 0)) { setError(tt("أدخل عدد أيام الضمان")); return; }
    if (Number(knet || 0) > due + 0.0005) { setError(tt("مبلغ كي نت أكبر من المستحق")); return; }
    const payments = ([['cash', Number(cash || 0)], ['knet', Number(knet || 0)]] as const).filter(([, a]) => a > 0).map(([method, amount]) => ({ method, amount }));
    setBusy(true);
    try {
      onDone(await repairsApi.deliver(ticket.id, { payments, warranty_days: days && days > 0 ? days : null, warranty_terms: days ? terms.trim() : undefined }, key));
    } catch (e) {
      setError((e as ApiError).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title={tt("تسليم الجهاز وتحصيل الفاتورة — {0}", ticket.number)} onClose={onClose} wide
      footer={<Button block className="btn--lg" loading={busy} loadingText={tt("جارٍ إصدار الفاتورة…")} onClick={submit}>{tt("تسليم وإصدار الفاتورة")}</Button>}>
      <div className="form">
        {error && <Alert tone="error">{error}</Alert>}
        <dl className="rsum">
          <div><dt>{tt("القطع")}</dt><dd>{money.format(t.parts_total)}</dd></div>
          <div><dt>{tt("أجور الصيانة")}</dt><dd>{money.format(t.labor)}</dd></div>
          {t.discount > 0 && <div><dt>{tt("الخصم")}</dt><dd>-{money.format(t.discount)}</dd></div>}
          <div className="rsum__total"><dt>{tt("الإجمالي")}</dt><dd>{money.format(t.total)}</dd></div>
          {t.deposit > 0 && <div><dt>{tt("العربون (يُخصم)")}</dt><dd>-{money.format(Math.min(t.deposit, t.total))}</dd></div>}
          <div className="rsum__total"><dt>{tt("المستحق الآن")}</dt><dd>{money.format(due)}</dd></div>
        </dl>
        {t.deposit > t.total && <Alert tone="warning">{tt("العربون أكبر من الفاتورة: يُرد الفرق {0} للعميل", money.format(t.deposit - t.total))}</Alert>}

        {due > 0 && (
          <div className="uform__grid">
            <div className="field">
              <label className="field__label" htmlFor="rd_cash">{tt("كاش")}</label>
              <input id="rd_cash" className="input input--ltr" inputMode="decimal" value={cash} onChange={(e) => setCash(e.target.value)} />
            </div>
            <div className="field">
              <label className="field__label" htmlFor="rd_knet">{tt("كي نت")}</label>
              <input id="rd_knet" className="input input--ltr" inputMode="decimal" value={knet} onChange={(e) => setKnet(e.target.value)} />
            </div>
          </div>
        )}
        {change > 0 && <p className="rsum__note">{tt("الباقي للعميل")} <b>{money.format(change)}</b></p>}
        {left > 0 && <p className="rsum__note rsum__note--due">{tt("المتبقي آجل على حساب العميل")} <b>{money.format(left)}</b></p>}

        <fieldset className="rwar">
          <legend>{tt("ضمان الصيانة")}</legend>
          <div className="chips" role="radiogroup" aria-label={tt("مدة الضمان")}>
            {WARRANTY_CHOICES.map(([d, label]) => (
              <button key={String(d)} type="button" role="radio" aria-checked={choice === d} className={`chip${choice === d ? ' is-on' : ''}`} onClick={() => setChoice(d)}>{label}</button>
            ))}
          </div>
          {choice === -1 && (
            <div className="field">
              <label className="field__label" htmlFor="rd_days">{tt("عدد الأيام")}</label>
              <input id="rd_days" className="input input--ltr" inputMode="numeric" value={custom} onChange={(e) => setCustom(e.target.value)} />
            </div>
          )}
          {choice !== null && (
            <div className="field">
              <label className="field__label" htmlFor="rd_terms">{tt("شروط الضمان")}</label>
              <textarea id="rd_terms" className="input" rows={2} value={terms} onChange={(e) => setTerms(e.target.value)} />
            </div>
          )}
        </fieldset>
      </div>
    </Dialog>
  );
}
