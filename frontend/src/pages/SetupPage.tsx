import { useEffect, useMemo, useState, type FormEvent } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { ApiError } from '../api/client';
import { setupApi } from '../api/setup';
import { saveSession } from '../auth/session';
import { AuthLayout } from '../components/layout/AuthLayout';
import { Alert } from '../components/ui/Alert';
import { Button } from '../components/ui/Button';
import { CurrencyPicker } from '../components/ui/CurrencyPicker';
import { PasswordField } from '../components/ui/PasswordField';
import { SelectField } from '../components/ui/SelectField';
import { TextField } from '../components/ui/TextField';
import { detectTimezone, timezoneGroups } from '../data/timezones';
import type { FieldErrors } from '../types/api';
import type { SetupField, SetupStatus } from '../types/setup';
import { toSetupPayload, validateSetup, type SetupForm } from '../validation/setup';

/** Order used to focus the first invalid field. */
const FIELD_ORDER: SetupField[] = [
  'company_name', 'phone', 'email', 'address', 'owner_name', 'password', 'password_confirmation', 'timezone', 'currency', 'license_key',
];

const EMPTY: SetupForm = {
  company_name: '', phone: '', email: '', address: '', owner_name: '',
  timezone: '', currency: '', password: '', password_confirmation: '', license_key: '',
};

export function SetupPage() {
  const navigate = useNavigate();
  const tz = useMemo(() => timezoneGroups(), []);

  const [status, setStatus] = useState<SetupStatus | null>(null);
  const [statusError, setStatusError] = useState<ApiError | null>(null);
  const [reload, setReload] = useState(0);

  const [form, setForm] = useState<SetupForm>(EMPTY);
  const [errors, setErrors] = useState<FieldErrors<SetupField>>({});
  const [formError, setFormError] = useState<ApiError | null>(null);
  const [requiresKey, setRequiresKey] = useState(false);
  const [submitting, setSubmitting] = useState(false);

  // Load setup status + smart defaults
  useEffect(() => {
    const ctrl = new AbortController();
    setStatusError(null);
    setupApi
      .status(ctrl.signal)
      .then((s) => {
        setStatus(s);
        setRequiresKey(s.license.requires_key);
        const known = new Set([...tz.common, ...tz.others].map((o) => o.value));
        const deviceTz = detectTimezone(s.defaults.timezone);
        setForm((f) => ({
          ...f,
          timezone: f.timezone || (known.has(deviceTz) ? deviceTz : s.defaults.timezone),
          currency: f.currency || s.defaults.currency,
        }));
      })
      .catch((e) => {
        if ((e as Error).name !== 'AbortError') setStatusError(e as ApiError);
      });
    return () => ctrl.abort();
  }, [reload, tz]);

  const update = (field: SetupField) => (value: string) => {
    setForm((f) => ({ ...f, [field]: value }));
    setErrors((e) => ({ ...e, [field]: undefined }));
    setFormError(null);
  };

  function focusFirst(errs: FieldErrors<SetupField>) {
    const field = FIELD_ORDER.find((f) => errs[f]);
    if (field) document.getElementById(field)?.focus();
  }

  async function onSubmit(e: FormEvent) {
    e.preventDefault();
    const v = validateSetup(form, { requiresLicenseKey: requiresKey });
    setErrors(v);
    if (Object.keys(v).length) {
      setFormError(null);
      focusFirst(v);
      return;
    }

    setSubmitting(true);
    setFormError(null);
    try {
      const res = await setupApi.create(toSetupPayload(form, { requiresLicenseKey: requiresKey }));
      saveSession(res);
      navigate('/login', { replace: true, state: { setupDone: true } });
    } catch (err) {
      const apiErr = err instanceof ApiError ? err : new ApiError('حدث خطأ غير متوقع', 0, 'unknown');
      const fieldErrs: FieldErrors<SetupField> = { ...(apiErr.fieldErrors as FieldErrors<SetupField>) };

      // The API asks for (or rejected) the license key → show the field with the message
      if (apiErr.code === 'license_key_required' || (apiErr.isLicense && apiErr.context?.field === 'license_key')) {
        setRequiresKey(true);
        fieldErrs.license_key = apiErr.message;
      }

      setErrors(fieldErrs);
      if (Object.keys(fieldErrs).length) focusFirst(fieldErrs);
      else setFormError(apiErr);
    } finally {
      setSubmitting(false);
    }
  }

  const footer = { prompt: 'لديك حساب بالفعل؟', to: '/login', label: 'تسجيل الدخول' };

  // ---- loading / status states ------------------------------------------------
  if (statusError) {
    return (
      <AuthLayout title="تسجيل شركة جديدة" switchTo={footer}>
        <div className="stack">
          <Alert tone="error">{statusError.message}</Alert>
          <Button variant="secondary" block onClick={() => setReload((n) => n + 1)}>إعادة المحاولة</Button>
        </div>
      </AuthLayout>
    );
  }

  if (!status) {
    return (
      <AuthLayout title="تسجيل شركة جديدة" switchTo={footer}>
        <div className="stack" aria-busy="true">
          <p>جارٍ التحقق من حالة النظام…</p>
        </div>
      </AuthLayout>
    );
  }

  if (!status.setup_required) {
    return (
      <AuthLayout title="تسجيل شركة جديدة" switchTo={footer}>
        <div className="stack">
          <Alert tone="warning" title="النظام مُهيأ مسبقاً">
            تم تسجيل الشركة على هذا النظام من قبل. يمكنك تسجيل الدخول بحساب المالك.
          </Alert>
          <Link className="btn btn--primary btn--block" to="/login">الذهاب لتسجيل الدخول</Link>
        </div>
      </AuthLayout>
    );
  }

  // ---- form -------------------------------------------------------------------
  return (
    <AuthLayout title="تسجيل شركة جديدة" subtitle="خطوة واحدة لتجهيز النظام لأول مرة. الحقول المعلّمة بـ * مطلوبة." wide switchTo={footer}>
      <form className="form" onSubmit={onSubmit} noValidate>
        {formError && (
          <Alert tone={formError.isLicense ? 'warning' : 'error'} title={formError.isLicense ? 'مشكلة في الترخيص' : undefined}>
            {formError.message}
            {formError.code === 'setup_completed' && <> — <Link to="/login">تسجيل الدخول</Link></>}
          </Alert>
        )}

        <section className="section" aria-labelledby="sec-company">
          <h2 id="sec-company" className="section__title">بيانات الشركة</h2>
          <div className="grid">
            <TextField id="company_name" label="اسم الشركة" value={form.company_name} onChange={update('company_name')}
              error={errors.company_name} required autoComplete="organization" className="grid__full" />
            <TextField id="phone" label="رقم الهاتف" value={form.phone} onChange={update('phone')} error={errors.phone}
              required ltr type="tel" inputMode="tel" autoComplete="tel" placeholder="+965 5000 0000" />
            <TextField id="email" label="البريد الإلكتروني" value={form.email} onChange={update('email')} error={errors.email}
              required ltr type="email" inputMode="email" autoComplete="email" autoCapitalize="none" spellCheck={false}
              hint="يُستخدم لتسجيل الدخول بحساب المالك" />
            <TextField id="address" label="الموقع / العنوان" value={form.address} onChange={update('address')} error={errors.address}
              optional autoComplete="street-address" className="grid__full" />
          </div>
        </section>

        <section className="section" aria-labelledby="sec-owner">
          <h2 id="sec-owner" className="section__title">حساب المالك</h2>
          <div className="grid">
            <TextField id="owner_name" label="اسم المدير / المالك" value={form.owner_name} onChange={update('owner_name')}
              error={errors.owner_name} required autoComplete="name" className="grid__full" />
            <PasswordField id="password" label="كلمة المرور" value={form.password} onChange={update('password')}
              error={errors.password} required autoComplete="new-password" hint="8 أحرف على الأقل" />
            <PasswordField id="password_confirmation" label="تأكيد كلمة المرور" value={form.password_confirmation}
              onChange={update('password_confirmation')} error={errors.password_confirmation} required autoComplete="new-password" />
          </div>
        </section>

        <section className="section" aria-labelledby="sec-region">
          <h2 id="sec-region" className="section__title">التوقيت والعملة</h2>
          <div className="grid">
            <SelectField id="timezone" label="المنطقة الزمنية" value={form.timezone} onChange={update('timezone')}
              error={errors.timezone} required className="grid__full" hint="تم اختيار توقيت جهازك تلقائياً"
              groups={[{ label: 'الأكثر استخداماً', options: tz.common }, { label: 'كل المناطق', options: tz.others }]} />
            <CurrencyPicker id="currency" value={form.currency} onChange={update('currency')} error={errors.currency}
              allowed={status.currencies.map((c) => c.code)} className="grid__full" />
          </div>
        </section>

        {requiresKey && (
          <section className="section" aria-labelledby="sec-license">
            <h2 id="sec-license" className="section__title">تفعيل الترخيص</h2>
            <TextField id="license_key" label="مفتاح الترخيص" value={form.license_key} onChange={update('license_key')}
              error={errors.license_key} required ltr autoCapitalize="characters" spellCheck={false}
              placeholder="XPOS-XXXXX-XXXXX-XXXXX-XXXXX" hint="المفتاح الذي استلمته عند شراء الاشتراك" />
          </section>
        )}

        <Button type="submit" block loading={submitting} loadingText="جارٍ إنشاء الحساب…">
          حفظ وإنشاء الحساب
        </Button>
      </form>
    </AuthLayout>
  );
}
