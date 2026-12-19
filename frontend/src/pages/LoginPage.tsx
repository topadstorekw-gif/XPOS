import { useEffect, useRef, useState, type FormEvent } from 'react';
import { Link, useLocation, useNavigate } from 'react-router-dom';
import { authApi } from '../api/auth';
import { ApiError } from '../api/client';
import { setupApi } from '../api/setup';
import { clearSession, getSession, saveSession } from '../auth/session';
import { AuthLayout } from '../components/layout/AuthLayout';
import { Alert } from '../components/ui/Alert';
import { Button } from '../components/ui/Button';
import { PasswordField } from '../components/ui/PasswordField';
import { TextField } from '../components/ui/TextField';
import type { FieldErrors } from '../types/api';
import type { AuthSession } from '../types/auth';
import { validateLogin, type LoginField, type LoginForm } from '../validation/login';

export function LoginPage() {
  const navigate = useNavigate();
  const location = useLocation();
  const justSetUp = (location.state as { setupDone?: boolean } | null)?.setupDone === true;

  const [form, setForm] = useState<LoginForm>({ username: '', password: '' });
  const [errors, setErrors] = useState<FieldErrors<LoginField>>({});
  const [formError, setFormError] = useState<ApiError | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [session, setSession] = useState<AuthSession | null>(() => getSession());
  const usernameRef = useRef<HTMLInputElement>(null);

  // Fresh installation → go straight to company setup
  useEffect(() => {
    const ctrl = new AbortController();
    setupApi
      .status(ctrl.signal)
      .then((s) => {
        if (s.setup_required) navigate('/setup', { replace: true });
      })
      .catch(() => {
        /* status is best-effort; login still works */
      });
    return () => ctrl.abort();
  }, [navigate]);

  const update = (field: LoginField) => (value: string) => {
    setForm((f) => ({ ...f, [field]: value }));
    setErrors((e) => ({ ...e, [field]: undefined }));
    setFormError(null);
  };

  async function onSubmit(e: FormEvent) {
    e.preventDefault();
    const v = validateLogin(form);
    setErrors(v);
    if (Object.keys(v).length) {
      document.getElementById(v.username ? 'username' : 'password')?.focus();
      return;
    }

    setSubmitting(true);
    setFormError(null);
    try {
      const s = await authApi.login({ username: form.username.trim(), password: form.password, device_name: 'web' });
      saveSession(s);
      setSession(s);
      setForm({ username: '', password: '' });
    } catch (err) {
      const apiErr = err instanceof ApiError ? err : new ApiError('حدث خطأ غير متوقع', 0, 'unknown');
      // Wrong credentials come back as a validation error on "username": show it once, at the top
      if (apiErr.status === 422 && apiErr.fieldErrors.password) {
        setErrors({ password: apiErr.fieldErrors.password });
      }
      setFormError(apiErr);
      usernameRef.current?.focus();
    } finally {
      setSubmitting(false);
    }
  }

  async function onLogout() {
    try {
      await authApi.logout();
    } catch {
      /* token may already be invalid */
    }
    clearSession();
    setSession(null);
    navigate('/login', { replace: true, state: null }); // drop the "account created" notice
  }

  if (session) {
    return (
      <AuthLayout title="تم تسجيل الدخول" subtitle={justSetUp ? 'تم إنشاء حساب الشركة بنجاح.' : undefined}>
        <section className="card" aria-label="بيانات الجلسة">
          <dl className="session">
            <dt>الاسم</dt>
            <dd>{session.user.name}</dd>
            <dt>الدور</dt>
            <dd>{session.role.name}</dd>
            <dt>الفرع</dt>
            <dd>{session.all_branches ? 'كل الأفرع' : (session.branch?.name ?? '—')}</dd>
          </dl>
          <Button variant="secondary" block onClick={onLogout}>تسجيل الخروج</Button>
        </section>
      </AuthLayout>
    );
  }

  return (
    <AuthLayout
      title="تسجيل الدخول"
      subtitle="أدخل بياناتك للدخول إلى النظام"
      footer={
        <>
          <span>أول مرة تستخدم النظام؟</span>
          <Link to="/setup">تسجيل شركة جديدة</Link>
        </>
      }
    >
      <form className="card form" onSubmit={onSubmit} noValidate>
        {justSetUp && <Alert tone="success">تم إنشاء حساب الشركة. سجّل دخولك الآن.</Alert>}

        {formError && (
          <Alert tone={formError.isLicense ? 'warning' : 'error'} title={formError.isLicense ? 'مشكلة في الترخيص' : undefined}>
            {formError.status === 422 ? 'بيانات الدخول غير صحيحة. تأكد من اسم المستخدم وكلمة المرور.' : formError.message}
          </Alert>
        )}

        <TextField
          ref={usernameRef}
          id="username"
          label="البريد الإلكتروني أو اسم المستخدم أو رقم الهاتف"
          value={form.username}
          onChange={update('username')}
          error={errors.username}
          required
          ltr
          autoComplete="username"
          autoCapitalize="none"
          spellCheck={false}
          inputMode="email"
        />

        <PasswordField
          id="password"
          label="كلمة المرور"
          value={form.password}
          onChange={update('password')}
          error={errors.password}
          required
          autoComplete="current-password"
        />

        <Button type="submit" block loading={submitting} loadingText="جارٍ تسجيل الدخول…">
          تسجيل الدخول
        </Button>
      </form>
    </AuthLayout>
  );
}
