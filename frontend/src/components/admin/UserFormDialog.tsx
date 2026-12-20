import { useState, type FormEvent } from 'react';
import type { ApiError } from '../../api/client';
import { usersApi } from '../../api/admin';
import type { BranchRow, RoleRow, UserRow } from '../../types/admin';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { Field } from '../ui/Field';
import { TextField } from '../ui/TextField';
import { tt } from '../../i18n';

type Form = Record<'name' | 'username' | 'email' | 'phone' | 'password' | 'role_id' | 'branch_id', string>;

/** Add / edit a user: role, home branch and extra branches. */
export function UserFormDialog({ user, roles, branches, onSaved, onClose }: { user?: UserRow; roles: RoleRow[]; branches: BranchRow[]; onSaved: (m: string) => void; onClose: () => void }) {
  const [f, setF] = useState<Form>({
    name: user?.name ?? '', username: user?.username ?? '', email: user?.email ?? '', phone: user?.phone ?? '', password: '',
    role_id: String(user?.role_id ?? roles.find((r) => r.slug === 'cashier')?.id ?? ''), branch_id: String(user?.branch_id ?? branches[0]?.id ?? ''),
  });
  const [extra, setExtra] = useState<number[]>(user?.branches.map((b) => b.id) ?? []);
  const [errors, setErrors] = useState<Partial<Form>>({});
  const [apiError, setApiError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const set = (k: keyof Form) => (v: string) => { setF((x) => ({ ...x, [k]: v })); setErrors((e) => ({ ...e, [k]: undefined })); };
  const role = roles.find((r) => String(r.id) === f.role_id);

  async function submit(e: FormEvent) {
    e.preventDefault();
    const errs: Partial<Form> = {};
    if (!f.name.trim()) errs.name = tt("أدخل الاسم");
    if (!/^[A-Za-z0-9_.-]{3,50}$/.test(f.username.trim())) errs.username = tt("اسم المستخدم: 3 أحرف إنجليزية/أرقام على الأقل");
    if (!user && f.password.length < 8) errs.password = tt("كلمة المرور 8 أحرف على الأقل");
    if (user && f.password && f.password.length < 8) errs.password = tt("كلمة المرور 8 أحرف على الأقل");
    if (!f.role_id) errs.role_id = tt("اختر الدور");
    if (role && !role.all_branches && !f.branch_id) errs.branch_id = tt("هذا الدور يتطلب فرعاً");
    setErrors(errs);
    if (Object.keys(errs).length) return;
    const body = {
      name: f.name.trim(), username: f.username.trim(), email: f.email.trim() || null, phone: f.phone.trim() || null,
      role_id: Number(f.role_id), branch_id: f.branch_id ? Number(f.branch_id) : null,
      branch_ids: role?.all_branches ? [] : extra.filter((id) => String(id) !== f.branch_id),
      ...(f.password ? { password: f.password } : {}),
    };
    setBusy(true);
    setApiError(null);
    try {
      if (user) await usersApi.update(user.id, body); else await usersApi.create(body);
      onSaved(user ? tt("تم حفظ بيانات {0}{1}", body.name, f.password ? tt(" وإنهاء جلساته") : '') : tt("تم إضافة المستخدم {0}", body.name));
    } catch (err) {
      const a = err as ApiError;
      if (Object.keys(a.fieldErrors).length) setErrors(a.fieldErrors as Partial<Form>); else setApiError(a.message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title={user ? tt("تعديل {0}", user.name) : tt("إضافة مستخدم")} onClose={onClose} wide>
      <form className="form" onSubmit={submit} noValidate>
        {apiError && <Alert tone="error">{apiError}</Alert>}
        <div className="row2">
          <TextField id="u_name" label={tt("الاسم")} value={f.name} onChange={set('name')} error={errors.name} required data-autofocus />
          <TextField id="u_username" label={tt("اسم المستخدم (للدخول)")} value={f.username} onChange={set('username')} error={errors.username} required ltr autoComplete="off" />
        </div>
        <div className="row2">
          <TextField id="u_phone" label={tt("الجوال")} value={f.phone} onChange={set('phone')} error={errors.phone} optional ltr type="tel" />
          <TextField id="u_email" label={tt("البريد الإلكتروني")} value={f.email} onChange={set('email')} error={errors.email} optional ltr type="email" />
        </div>
        <TextField id="u_password" label={user ? tt("كلمة مرور جديدة") : tt("كلمة المرور")} value={f.password} onChange={set('password')} error={errors.password}
          required={!user} optional={!!user} ltr type="password" autoComplete="new-password" hint={user ? tt("اتركها فارغة للإبقاء على الحالية") : undefined} />
        <div className="row2">
          <Field id="u_role" label={tt("الدور")} required error={errors.role_id}>
            <select id="u_role" className="input" value={f.role_id} onChange={(e) => set('role_id')(e.target.value)}>
              <option value="">{tt("— اختر —")}</option>
              {roles.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
            </select>
          </Field>
          <Field id="u_branch" label={tt("الفرع الأساسي")} required={!role?.all_branches} error={errors.branch_id}>
            <select id="u_branch" className="input" value={f.branch_id} onChange={(e) => set('branch_id')(e.target.value)}>
              <option value="">—</option>
              {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select>
          </Field>
        </div>
        {role?.all_branches ? <p className="form__note">{tt("هذا الدور يصل إلى جميع الفروع.")}</p> : branches.length > 1 && (
          <fieldset className="pset">
            <legend>{tt("فروع إضافية يعمل بها")}</legend>
            <div className="imeipick">
              {branches.filter((b) => String(b.id) !== f.branch_id).map((b) => (
                <label key={b.id} className="check">
                  <input type="checkbox" checked={extra.includes(b.id)} onChange={(e) => setExtra((x) => (e.target.checked ? [...x, b.id] : x.filter((i) => i !== b.id)))} />
                  <span>{b.name}</span>
                </label>
              ))}
            </div>
          </fieldset>
        )}
        <Button type="submit" block loading={busy} loadingText={tt("جارٍ الحفظ…")}>{user ? tt("حفظ") : tt("إضافة المستخدم")}</Button>
      </form>
    </Dialog>
  );
}
