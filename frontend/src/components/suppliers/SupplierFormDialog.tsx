import { useEffect, useState, type FormEvent } from 'react';
import type { ApiError } from '../../api/client';
import { purchasesApi, suppliersApi } from '../../api/suppliers';
import { can } from '../../auth/RequireAuth';
import { getSession } from '../../auth/session';
import type { SupplierPayload, SupplierRow } from '../../types/suppliers';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { Field } from '../ui/Field';
import { TextField } from '../ui/TextField';
import { tt } from '../../i18n';

type Form = Record<'name' | 'phone' | 'phone_alt' | 'branch_id' | 'notes' | 'opening_balance', string>;

/** Add / edit supplier: name, mobile, phone, branch, notes, opening balance (on create only). */
export function SupplierFormDialog({ supplier, onSaved, onClose }: { supplier?: SupplierRow; onSaved: (s: SupplierRow) => void; onClose: () => void }) {
  const me = getSession();
  const [f, setF] = useState<Form>({
    name: supplier?.name ?? '', phone: supplier?.phone ?? '', phone_alt: supplier?.phone_alt ?? '',
    branch_id: String(supplier?.branch_id ?? me?.branch?.id ?? ''), notes: supplier?.notes ?? '', opening_balance: '',
  });
  const [obSide, setObSide] = useState<'we_owe' | 'he_owes'>('we_owe');
  const [branches, setBranches] = useState<{ id: number; name: string }[]>(me?.branch ? [me.branch] : []);
  const [errors, setErrors] = useState<Partial<Form>>({});
  const [apiError, setApiError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const set = (k: keyof Form) => (v: string) => { setF((x) => ({ ...x, [k]: v })); setErrors((e) => ({ ...e, [k]: undefined })); };

  useEffect(() => { if (can('branches.view')) purchasesApi.branches().then(setBranches).catch(() => {}); }, []);

  async function submit(e: FormEvent) {
    e.preventDefault();
    const errs: Partial<Form> = {};
    if (!f.name.trim()) errs.name = tt("يرجى إدخال اسم المورد");
    if (f.phone && !/^\+?[0-9 ]{7,20}$/.test(f.phone.trim())) errs.phone = tt("رقم الجوال غير صحيح");
    if (f.phone_alt && !/^\+?[0-9 ]{7,20}$/.test(f.phone_alt.trim())) errs.phone_alt = tt("رقم الهاتف غير صحيح");
    if (f.opening_balance && !(Number(f.opening_balance) >= 0)) errs.opening_balance = tt("أدخل مبلغاً صحيحاً");
    setErrors(errs);
    if (Object.keys(errs).length) return;

    const ob = Number(f.opening_balance || 0);
    const body: SupplierPayload = {
      name: f.name.trim(), phone: f.phone.trim() || undefined, phone_alt: f.phone_alt.trim() || undefined,
      branch_id: f.branch_id ? Number(f.branch_id) : null, notes: f.notes.trim() || undefined,
      ...(supplier ? {} : { opening_balance: obSide === 'we_owe' ? ob : -ob }),
    };
    setBusy(true);
    setApiError(null);
    try {
      onSaved(supplier ? await suppliersApi.update(supplier.id, body) : await suppliersApi.create(body));
    } catch (err) {
      const a = err as ApiError;
      if (Object.keys(a.fieldErrors ?? {}).length) setErrors(a.fieldErrors as Partial<Form>);
      else setApiError(a.message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title={supplier ? tt("تعديل بيانات {0}", supplier.name) : tt("إضافة مورد جديد")} onClose={onClose} wide>
      <form className="form" onSubmit={submit} noValidate>
        {apiError && <Alert tone="error">{apiError}</Alert>}
        <TextField id="s_name" label={tt("اسم المورد")} value={f.name} onChange={set('name')} error={errors.name} required autoComplete="off" data-autofocus />
        <div className="row2">
          <TextField id="s_phone" label={tt("الجوال")} value={f.phone} onChange={set('phone')} error={errors.phone} optional ltr type="tel" inputMode="tel" autoComplete="off" />
          <TextField id="s_phone_alt" label={tt("الهاتف")} value={f.phone_alt} onChange={set('phone_alt')} error={errors.phone_alt} optional ltr type="tel" inputMode="tel" autoComplete="off" />
        </div>
        <Field id="s_branch" label={tt("الفرع")} optional>
          <select id="s_branch" className="input" value={f.branch_id} onChange={(e) => set('branch_id')(e.target.value)}>
            <option value="">{tt("كل الفروع")}</option>
            {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
          </select>
        </Field>
        {!supplier && (
          <fieldset className="pset">
            <legend>{tt("الرصيد الافتتاحي")}</legend>
            <div className="seg" role="radiogroup" aria-label={tt("اتجاه الرصيد")}>
              <button type="button" role="radio" aria-checked={obSide === 'we_owe'} className="seg__btn" onClick={() => setObSide('we_owe')}>{tt("نحن مدينون له")}</button>
              <button type="button" role="radio" aria-checked={obSide === 'he_owes'} className="seg__btn" onClick={() => setObSide('he_owes')}>{tt("هو مدين لنا")}</button>
            </div>
            <TextField id="s_ob" label={tt("المبلغ")} value={f.opening_balance} onChange={set('opening_balance')} error={errors.opening_balance} optional ltr inputMode="decimal" placeholder="0.000" />
          </fieldset>
        )}
        <Field id="s_notes" label={tt("ملاحظات")} optional>
          <textarea id="s_notes" className="input textarea" rows={3} value={f.notes} onChange={(e) => set('notes')(e.target.value)} />
        </Field>
        <Button type="submit" block loading={busy} loadingText={tt("جارٍ الحفظ…")}>{supplier ? tt("حفظ التعديلات") : tt("إضافة المورد")}</Button>
      </form>
    </Dialog>
  );
}
