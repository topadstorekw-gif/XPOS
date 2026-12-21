import { useState, type FormEvent } from 'react';
import type { ApiError } from '../../api/client';
import { tt } from '../../i18n';
import { CUSTOMER_METHODS, paymentRef, type PaymentMethod } from '../../lib/paymentMethods';
import { MethodPicker, ReferenceField } from '../pos/MethodPicker';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';

export interface AskField { key: string; label: string; type?: 'text' | 'number' | 'textarea'; initial?: string; required?: boolean; max?: number }

/**
 * Small in-page form (price / scrap reason / deposit / cancel reason) — used instead of window.prompt,
 * which the iOS app's WebView does not show. method: adds the payment method choice, and with reference: true also
 * the optional reference of an electronic payment (3rd argument of onSubmit).
 */
export function RepairAskDialog({ title, fields, method, note, submit, danger, onSubmit, onClose }: {
  title: string; fields: AskField[]; method?: { cashOpen: boolean | null; reference?: boolean }; note?: string; submit: string; danger?: boolean;
  onSubmit: (v: Record<string, string>, method: PaymentMethod, reference?: string) => Promise<void>; onClose: () => void;
}) {
  const [v, setV] = useState<Record<string, string>>(() => Object.fromEntries(fields.map((f) => [f.key, f.initial ?? ''])));
  const [pay, setPay] = useState<PaymentMethod>(method?.cashOpen === false ? 'knet' : 'cash');
  const [reference, setReference] = useState('');
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function go(e: FormEvent) {
    e.preventDefault();
    const errs: Record<string, string> = {};
    for (const f of fields) {
      const x = (v[f.key] ?? '').trim();
      if (f.required && !x) errs[f.key] = tt("مطلوب");
      else if (f.type === 'number' && x !== '' && (!(Number(x) >= 0) || (f.max !== undefined && Number(x) > f.max))) errs[f.key] = tt("قيمة غير صحيحة");
    }
    if (method && pay === 'cash' && method.cashOpen === false) errs._ = tt("افتح الوردية لاستلام العربون نقداً، أو اختر طريقة غير نقدية");
    setErrors(errs);
    if (Object.keys(errs).length) return;
    setBusy(true);
    setError(null);
    try {
      await onSubmit(Object.fromEntries(Object.entries(v).map(([k, x]) => [k, x.trim()])), pay, paymentRef(pay, reference));
    } catch (err) {
      setError((err as ApiError).message);
      setBusy(false);
    }
  }

  return (
    <Dialog title={title} onClose={onClose}
      footer={<><Button variant="secondary" onClick={onClose}>{tt("رجوع")}</Button><Button type="submit" form="rask" loading={busy} className={danger ? 'btn--danger' : undefined}>{submit}</Button></>}>
      <form id="rask" className="form" onSubmit={go} noValidate>
        {error && <Alert tone="error">{error}</Alert>}
        {note && <Alert tone="warning">{note}</Alert>}
        {fields.map((f, i) => (
          <div className="field" key={f.key}>
            <label className="field__label" htmlFor={`ra_${f.key}`}>{f.label}</label>
            {f.type === 'textarea' ? (
              <textarea id={`ra_${f.key}`} className="input" rows={3} dir="auto" autoFocus={i === 0} value={v[f.key]} onChange={(e) => setV({ ...v, [f.key]: e.target.value })} aria-invalid={!!errors[f.key]} />
            ) : (
              <input id={`ra_${f.key}`} className={`input${f.type === 'number' ? ' input--ltr' : ''}`} inputMode={f.type === 'number' ? 'decimal' : undefined} dir="auto" autoFocus={i === 0}
                value={v[f.key]} onChange={(e) => setV({ ...v, [f.key]: e.target.value })} aria-invalid={!!errors[f.key]} />
            )}
            {errors[f.key] && <span className="field__error">{errors[f.key]}</span>}
          </div>
        ))}
        {method && <MethodPicker methods={CUSTOMER_METHODS} value={pay} onChange={setPay} />}
        {method?.reference && <ReferenceField id="ra_ref" method={pay} value={reference} onChange={setReference} />}
        {errors._ && <span className="field__error">{errors._}</span>}
      </form>
    </Dialog>
  );
}
