import { useState, type FormEvent } from 'react';
import type { ApiError } from '../../api/client';
import { branchesApi } from '../../api/admin';
import type { BranchRow } from '../../types/admin';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { TextField } from '../ui/TextField';
import { tt } from '../../i18n';

type Form = Record<'code' | 'name' | 'phone' | 'address', string>;

export function BranchFormDialog({ branch, onSaved, onClose }: { branch?: BranchRow; onSaved: () => void; onClose: () => void }) {
  const [f, setF] = useState<Form>({ code: branch?.code ?? '', name: branch?.name ?? '', phone: branch?.phone ?? '', address: branch?.address ?? '' });
  const [errors, setErrors] = useState<Partial<Form>>({});
  const [apiError, setApiError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const set = (k: keyof Form) => (v: string) => { setF((x) => ({ ...x, [k]: v })); setErrors((e) => ({ ...e, [k]: undefined })); };

  async function submit(e: FormEvent) {
    e.preventDefault();
    const errs: Partial<Form> = {};
    if (!f.name.trim()) errs.name = tt("أدخل اسم الفرع");
    if (!f.code.trim()) errs.code = tt("أدخل رمز الفرع");
    if (f.phone && !/^\+?[0-9 ]{7,20}$/.test(f.phone.trim())) errs.phone = tt("رقم الهاتف غير صحيح");
    setErrors(errs);
    if (Object.keys(errs).length) return;
    setBusy(true);
    setApiError(null);
    try {
      const body = { code: f.code.trim().toUpperCase(), name: f.name.trim(), phone: f.phone.trim() || null, address: f.address.trim() || null };
      if (branch) await branchesApi.update(branch.id, body); else await branchesApi.create(body);
      onSaved();
    } catch (err) {
      const a = err as ApiError;
      if (Object.keys(a.fieldErrors).length) setErrors(a.fieldErrors as Partial<Form>); else setApiError(a.message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title={branch ? tt("تعديل {0}", branch.name) : tt("إضافة فرع جديد")} onClose={onClose}>
      <form className="form" onSubmit={submit} noValidate>
        {apiError && <Alert tone="error">{apiError}</Alert>}
        <TextField id="b_name" label={tt("اسم الفرع")} value={f.name} onChange={set('name')} error={errors.name} required autoComplete="off" data-autofocus />
        <TextField id="b_code" label={tt("رمز الفرع")} hint={tt("يظهر في أرقام الفواتير، مثل B02")} value={f.code} onChange={set('code')} error={errors.code} required ltr autoComplete="off" />
        <TextField id="b_phone" label={tt("رقم الهاتف")} value={f.phone} onChange={set('phone')} error={errors.phone} optional ltr type="tel" inputMode="tel" />
        <TextField id="b_address" label={tt("العنوان")} value={f.address} onChange={set('address')} optional />
        <Button type="submit" block loading={busy} loadingText={tt("جارٍ الحفظ…")}>{branch ? tt("حفظ التعديلات") : tt("إضافة الفرع")}</Button>
      </form>
    </Dialog>
  );
}
