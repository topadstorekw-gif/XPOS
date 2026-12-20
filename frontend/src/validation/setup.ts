import type { FieldErrors } from '../types/api';
import type { SetupField, SetupPayload } from '../types/setup';
import { email, first, maxLength, minLength, phone, required } from './rules';
import { tt } from '../i18n';

export type SetupForm = Required<SetupPayload>;

export function validateSetup(form: SetupForm, opts: { requiresLicenseKey: boolean }): FieldErrors<SetupField> {
  const e: FieldErrors<SetupField> = {};
  const set = (field: SetupField, error: string | null) => {
    if (error) e[field] = error;
  };

  set('company_name', first(required(form.company_name, tt("اسم الشركة")), maxLength(form.company_name, 150, tt("اسم الشركة"))));
  set('phone', first(required(form.phone, tt("رقم الهاتف")), phone(form.phone)));
  set('email', first(required(form.email, tt("البريد الإلكتروني")), email(form.email)));
  set('address', maxLength(form.address, 255, tt("العنوان")));
  set('owner_name', first(required(form.owner_name, tt("اسم المالك")), maxLength(form.owner_name, 150, tt("اسم المالك"))));
  set('timezone', form.timezone ? null : tt("يرجى اختيار المنطقة الزمنية"));
  set('currency', form.currency ? null : tt("يرجى اختيار العملة"));
  set('password', first(required(form.password, tt("كلمة المرور")), minLength(form.password, 8, tt("كلمة المرور"))));
  set(
    'password_confirmation',
    first(required(form.password_confirmation, tt("تأكيد كلمة المرور")), form.password !== form.password_confirmation ? tt("كلمتا المرور غير متطابقتين") : null),
  );

  if (opts.requiresLicenseKey) {
    set('license_key', required(form.license_key, tt("مفتاح الترخيص")));
  }

  return e;
}

/** Builds the API payload (trimmed, optional fields omitted when empty). */
export function toSetupPayload(form: SetupForm, opts: { requiresLicenseKey: boolean }): SetupPayload {
  return {
    company_name: form.company_name.trim(),
    phone: form.phone.trim(),
    email: form.email.trim().toLowerCase(),
    address: form.address.trim() || undefined,
    owner_name: form.owner_name.trim(),
    timezone: form.timezone,
    currency: form.currency,
    password: form.password,
    password_confirmation: form.password_confirmation,
    license_key: opts.requiresLicenseKey ? form.license_key.trim() : undefined,
  };
}
