import { useState, type FormEvent } from 'react';
import type { ApiError } from '../../api/client';
import { customersApi } from '../../api/customers';
import type { CustomerPayload, CustomerRecord } from '../../types/customers';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { TextField } from '../ui/TextField';
import { tt } from '../../i18n';

type Form = Record<'name' | 'phone' | 'phone_alt' | 'email' | 'address' | 'credit_limit' | 'notes', string>;

const from = (c?: CustomerRecord): Form => ({
  name: c?.name ?? '', phone: c?.phone ?? '', phone_alt: c?.phone_alt ?? '', email: c?.email ?? '',
  address: c?.address ?? '', credit_limit: c?.credit_limit != null ? String(c.credit_limit) : '', notes: c?.notes ?? '',
});

/** Add / edit customer: name, mobile, phone, email, address, credit limit, internal notes. */
export function CustomerFormDialog({ customer, onSaved, onClose }: { customer?: CustomerRecord; onSaved: (c: CustomerRecord) => void; onClose: () => void }) {
  const [f, setF] = useState<Form>(from(customer));
  const [errors, setErrors] = useState<Partial<Form>>({});
  const [apiError, setApiError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const set = (k: keyof Form) => (v: string) => { setF((x) => ({ ...x, [k]: v })); setErrors((e) => ({ ...e, [k]: undefined })); };

  async function submit(e: FormEvent) {
    e.preventDefault();
    const errs: Partial<Form> = {};
    if (!f.name.trim()) errs.name = tt("يرجى إدخال اسم العميل");
    if (f.phone && !/^\+?[0-9 ]{7,20}$/.test(f.phone.trim())) errs.phone = tt("رقم الجوال غير صحيح");
    if (f.phone_alt && !/^\+?[0-9 ]{7,20}$/.test(f.phone_alt.trim())) errs.phone_alt = tt("رقم الهاتف غير صحيح");
    if (f.email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(f.email.trim())) errs.email = tt("البريد الإلكتروني غير صحيح");
    if (f.credit_limit && !(Number(f.credit_limit) >= 0)) errs.credit_limit = tt("قيمة غير صحيحة");
    setErrors(errs);
    if (Object.keys(errs).length) return;

    const body: CustomerPayload = {
      name: f.name.trim(), phone: f.phone.trim() || null, phone_alt: f.phone_alt.trim() || null, email: f.email.trim() || null,
      address: f.address.trim() || null, credit_limit: f.credit_limit === '' ? null : Number(f.credit_limit), notes: f.notes.trim() || null,
    };
    setBusy(true);
    setApiError(null);
    try {
      onSaved(customer ? await customersApi.update(customer.id, body) : await customersApi.create(body));
    } catch (err) {
      const a = err as ApiError;
      const fe = a.fieldErrors ?? {};
      if (Object.keys(fe).length) setErrors(fe as Partial<Form>);
      else setApiError(a.message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title={customer ? tt("تعديل بيانات {0}", customer.name) : tt("إضافة عميل جديد")} onClose={onClose} wide>
      <form className="form" onSubmit={submit} noValidate>
        {apiError && <Alert tone="error">{apiError}</Alert>}
        <TextField id="c_name" label={tt("اسم العميل")} value={f.name} onChange={set('name')} error={errors.name} required autoComplete="off" data-autofocus />
        <div className="row2">
          <TextField id="c_phone" label={tt("الجوال (واتساب)")} value={f.phone} onChange={set('phone')} error={errors.phone} optional ltr type="tel" inputMode="tel" autoComplete="off" />
          <TextField id="c_phone_alt" label={tt("الهاتف")} value={f.phone_alt} onChange={set('phone_alt')} error={errors.phone_alt} optional ltr type="tel" inputMode="tel" autoComplete="off" />
        </div>
        <div className="row2">
          <TextField id="c_email" label={tt("البريد الإلكتروني")} value={f.email} onChange={set('email')} error={errors.email} optional ltr type="email" autoComplete="off" />
          <TextField id="c_limit" label={tt("الحد الائتماني")} value={f.credit_limit} onChange={set('credit_limit')} error={errors.credit_limit} optional ltr inputMode="decimal" hint={tt("اتركه فارغاً بدون حد")} />
        </div>
        <TextField id="c_address" label={tt("العنوان")} value={f.address} onChange={set('address')} error={errors.address} optional autoComplete="off" />
        <div className="field">
          <label className="field__label" htmlFor="c_notes">{tt("ملاحظات داخلية")} <span className="field__opt">{tt("(اختياري — للموظفين فقط)")}</span></label>
          <textarea id="c_notes" className="input textarea" rows={3} value={f.notes} onChange={(e) => set('notes')(e.target.value)} />
        </div>
        {!customer && <p className="form__note">{tt("يُسجَّل العميل على فرعك الحالي.")}</p>}
        <Button type="submit" block loading={busy} loadingText={tt("جارٍ الحفظ…")}>{customer ? tt("حفظ التعديلات") : tt("إضافة العميل")}</Button>
      </form>
    </Dialog>
  );
}
