import { useEffect, useState } from 'react';
import { LICENSE_LOCK_EVENT, request, type LicenseLockDetail } from '../../api/client';
import { Button } from '../ui/Button';
import { Alert } from '../ui/Alert';

const REASONS: Record<string, string> = {
  license_expired: 'انتهت صلاحية الترخيص.',
  license_suspended: 'تم إيقاف الترخيص من الخادم الرئيسي.',
  license_revoked: 'تم إلغاء الترخيص.',
  license_domain: 'هذا النطاق غير مرخص لهذا النظام.',
  license_unverified: 'تعذر الاتصال بخادم الترخيص الرسمي.',
  license_missing: 'لم يتم إدخال مفتاح الترخيص.',
  license_mismatch: 'مفتاح الترخيص لا يطابق بيانات التحقق.',
  context_missing: 'تم تجاوز طبقة الحماية في النظام.',
  context_invalid: 'تم تجاوز طبقة الحماية في النظام.',
  module_not_licensed: 'هذه الوحدة غير مشمولة في الترخيص.',
  integrity_failed: 'تم تعديل ملفات النظام. يرجى إعادة تثبيت النسخة الرسمية.',
};

/** Full-screen hard lock shown on any 423 LICENSE_LOCKED answer. Data is never touched; only renew/reconnect. */
export function LicenseLockScreen() {
  const [lock, setLock] = useState<LicenseLockDetail | null>(null);
  const [checking, setChecking] = useState(false);
  const [stillLocked, setStillLocked] = useState(false);

  useEffect(() => {
    const onLock = (e: Event) => setLock((e as CustomEvent<LicenseLockDetail>).detail);
    window.addEventListener(LICENSE_LOCK_EVENT, onLock);
    return () => window.removeEventListener(LICENSE_LOCK_EVENT, onLock);
  }, []);

  if (!lock) return null;

  const retry = async () => {
    setChecking(true);
    setStillLocked(false);
    try {
      await request('/license/status', { auth: false });
      setLock(null);
    } catch {
      setStillLocked(true);
    } finally {
      setChecking(false);
    }
  };

  return (
    <div className="lock" role="alertdialog" aria-modal="true" aria-labelledby="lock-title" aria-describedby="lock-desc">
      <div className="lock__box">
        <span className="lock__icon" aria-hidden="true">🔒</span>
        <h1 id="lock-title" className="lock__title">تم إيقاف النظام</h1>
        <p id="lock-desc" className="lock__text">
          {REASONS[lock.reason] ?? lock.message}
          <br />
          يرجى تجديد الترخيص أو إعادة ربط الـ API الرسمي. بياناتك محفوظة بالكامل ولم يتم حذف أي شيء.
        </p>
        {stillLocked && <Alert tone="warning">ما زال الترخيص غير صالح. تواصل مع المزوّد لتجديده.</Alert>}
        <Button block loading={checking} loadingText="جارٍ التحقق..." onClick={retry}>إعادة التحقق من الترخيص</Button>
        <p className="lock__code" dir="ltr">LICENSE_LOCKED · {lock.reason}</p>
      </div>
    </div>
  );
}
