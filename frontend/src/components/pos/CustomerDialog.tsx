import { useEffect, useState, type FormEvent } from 'react';
import { ApiError } from '../../api/client';
import { posApi } from '../../api/pos';
import type { Customer } from '../../types/pos';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { TextField } from '../ui/TextField';
import { tt } from '../../i18n';
import { Icon } from '../ui/Icon';

interface Props {
  canCreate: boolean;
  onPick: (c: Customer) => void;
  onClose: () => void;
}

/** Find an existing customer (name / phone) or add one quickly (name + phone). */
export function CustomerDialog({ canCreate, onPick, onClose }: Props) {
  const [search, setSearch] = useState('');
  const [list, setList] = useState<Customer[]>([]);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [adding, setAdding] = useState(false);
  const [form, setForm] = useState({ name: '', phone: '' });
  const [errors, setErrors] = useState<{ name?: string; phone?: string }>({});
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    const ctrl = new AbortController();
    const t = setTimeout(() => {
      setLoading(true);
      posApi.customers(search.trim(), ctrl.signal)
        .then((r) => { setList(r); setError(null); })
        .catch((e) => (e as Error).name !== 'AbortError' && setError((e as Error).message))
        .finally(() => setLoading(false));
    }, 250);
    return () => { clearTimeout(t); ctrl.abort(); };
  }, [search]);

  async function save(e: FormEvent) {
    e.preventDefault();
    const errs: typeof errors = {};
    if (!form.name.trim()) errs.name = tt("يرجى إدخال اسم العميل");
    if (form.phone && !/^\+?[0-9 ]{6,20}$/.test(form.phone.trim())) errs.phone = tt("رقم الهاتف غير صحيح");
    setErrors(errs);
    if (Object.keys(errs).length) return;

    setSaving(true);
    try {
      const c = await posApi.createCustomer({ name: form.name.trim(), phone: form.phone.trim() || undefined });
      onPick(c);
    } catch (err) {
      const apiErr = err as ApiError;
      if (apiErr.fieldErrors?.phone) setErrors({ phone: apiErr.fieldErrors.phone });
      else if (apiErr.fieldErrors?.name) setErrors({ name: apiErr.fieldErrors.name });
      else setError(apiErr.message);
    } finally {
      setSaving(false);
    }
  }

  return (
    <Dialog title={adding ? tt("إضافة عميل سريع") : tt("اختيار عميل")} onClose={onClose}>
      {error && <Alert tone="error">{error}</Alert>}
      {adding ? (
        <form className="form" onSubmit={save} noValidate>
          <TextField id="c_name" label={tt("اسم العميل")} value={form.name} onChange={(v) => setForm((f) => ({ ...f, name: v }))} error={errors.name} required autoComplete="off" />
          <TextField id="c_phone" label={tt("رقم الهاتف")} value={form.phone} onChange={(v) => setForm((f) => ({ ...f, phone: v }))} error={errors.phone} optional ltr type="tel" inputMode="tel" />
          <div className="row2">
            <Button type="button" variant="secondary" onClick={() => setAdding(false)}>{tt("رجوع")}</Button>
            <Button type="submit" loading={saving} loadingText={tt("جارٍ الحفظ…")}>{tt("حفظ واختيار")}</Button>
          </div>
        </form>
      ) : (
        <>
          <input className="input" type="search" placeholder={tt("ابحث بالاسم أو رقم الهاتف")} value={search}
            onChange={(e) => setSearch(e.target.value)} aria-label={tt("بحث عن عميل")} />
          <ul className="picklist" aria-busy={loading}>
            {list.map((c) => (
              <li key={c.id}>
                <button type="button" className="picklist__item" onClick={() => onPick(c)}>
                  <span className="picklist__name">{c.name}</span>
                  <span className="picklist__meta" dir="ltr">{c.phone ?? ''}</span>
                </button>
              </li>
            ))}
            {!loading && list.length === 0 && <li className="picklist__empty">{tt("لا يوجد عملاء مطابقون")}</li>}
          </ul>
          {canCreate && (
            <Button variant="secondary" block onClick={() => { setAdding(true); setForm({ name: /^[+0-9 ]+$/.test(search) ? '' : search, phone: /^[+0-9 ]+$/.test(search) ? search : '' }); }}>
              <Icon name="plus" size={18} />{tt("عميل جديد")}
            </Button>
          )}
        </>
      )}
    </Dialog>
  );
}
