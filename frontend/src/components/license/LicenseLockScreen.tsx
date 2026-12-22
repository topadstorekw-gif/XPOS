import { useEffect, useState } from 'react';
import { LICENSE_LOCK_EVENT, request, type LicenseLockDetail } from '../../api/client';
import { Button } from '../ui/Button';
import { Alert } from '../ui/Alert';
import { tt } from '../../i18n';
import { Icon } from '../ui/Icon';

const REASONS: Record<string, string> = {
  license_expired: tt("انتهت صلاحية الترخيص."),
  license_suspended: tt("تم إيقاف الترخيص من الخادم الرئيسي."),
  license_revoked: tt("تم إلغاء الترخيص."),
  license_domain: tt("هذا النطاق غير مرخص لهذا النظام."),
  license_unverified: tt("تعذر الاتصال بخادم الترخيص الرسمي."),
  license_missing: tt("لم يتم إدخال مفتاح الترخيص."),
  license_mismatch: tt("مفتاح الترخيص لا يطابق بيانات التحقق."),
  context_missing: tt("تم تجاوز طبقة الحماية في النظام."),
  context_invalid: tt("تم تجاوز طبقة الحماية في النظام."),
  module_not_licensed: tt("هذه الوحدة غير مشمولة في الترخيص."),
  integrity_failed: tt("تم تعديل ملفات النظام. يرجى إعادة تثبيت النسخة الرسمية."),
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
        <span className="lock__icon" aria-hidden="true"><Icon name="lock" size={44} /></span>
        <h1 id="lock-title" className="lock__title">{tt("تم إيقاف النظام")}</h1>
        <p id="lock-desc" className="lock__text">
          {REASONS[lock.reason] ?? lock.message}
          <br />
          {tt("يرجى تجديد الترخيص أو إعادة ربط الـ API الرسمي. بياناتك محفوظة بالكامل ولم يتم حذف أي شيء.")}
        </p>
        {stillLocked && <Alert tone="warning">{tt("ما زال الترخيص غير صالح. تواصل مع المزوّد لتجديده.")}</Alert>}
        <Button block loading={checking} loadingText={tt("جارٍ التحقق...")} onClick={retry}>{tt("إعادة التحقق من الترخيص")}</Button>
        <p className="lock__code" dir="ltr">LICENSE_LOCKED · {lock.reason}</p>
      </div>
    </div>
  );
}
