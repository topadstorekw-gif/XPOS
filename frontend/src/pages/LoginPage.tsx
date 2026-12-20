import { useEffect, useRef, useState, type FormEvent } from 'react';
import { Navigate, useLocation, useNavigate } from 'react-router-dom';
import { authApi } from '../api/auth';
import { ApiError } from '../api/client';
import { setupApi } from '../api/setup';
import { getSession, saveSession } from '../auth/session';
import { AuthLayout } from '../components/layout/AuthLayout';
import { Alert } from '../components/ui/Alert';
import { Button } from '../components/ui/Button';
import { PasswordField } from '../components/ui/PasswordField';
import { TextField } from '../components/ui/TextField';
import type { FieldErrors } from '../types/api';
import type { AuthSession } from '../types/auth';
import { validateLogin, type LoginField, type LoginForm } from '../validation/login';
import { tt } from '../i18n';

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
      navigate('/apps', { replace: true });
    } catch (err) {
      const apiErr = err instanceof ApiError ? err : new ApiError(tt("حدث خطأ غير متوقع"), 0, 'unknown');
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

  if (session) return <Navigate to="/apps" replace />;

  return (
    <AuthLayout
      title={tt("تسجيل الدخول")}
      subtitle={tt("أدخل بياناتك للدخول إلى النظام")}
      switchTo={{ prompt: tt("أول مرة تستخدم XPOS؟"), to: '/setup', label: tt("تسجيل شركة جديدة") }}
    >
      <form className="form" onSubmit={onSubmit} noValidate>
        {justSetUp && <Alert tone="success">{tt("تم إنشاء حساب الشركة. سجّل دخولك الآن.")}</Alert>}

        {formError && (
          <Alert tone={formError.isLicense ? 'warning' : 'error'} title={formError.isLicense ? tt("مشكلة في الترخيص") : undefined}>
            {formError.status === 422 ? tt("بيانات الدخول غير صحيحة. تأكد من اسم المستخدم وكلمة المرور.") : formError.message}
          </Alert>
        )}

        <TextField
          ref={usernameRef}
          id="username"
          label={tt("البريد الإلكتروني أو اسم المستخدم أو رقم الهاتف")}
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
          label={tt("كلمة المرور")}
          value={form.password}
          onChange={update('password')}
          error={errors.password}
          required
          autoComplete="current-password"
        />

        <Button type="submit" block loading={submitting} loadingText={tt("جارٍ تسجيل الدخول…")}>
          {tt("تسجيل الدخول")}
        </Button>
      </form>
    </AuthLayout>
  );
}
