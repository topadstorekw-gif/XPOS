import type { FieldErrors } from '../types/api';
import { first, required } from './rules';
import { tt } from '../i18n';

export type LoginField = 'username' | 'password';

export interface LoginForm {
  username: string;
  password: string;
}

export function validateLogin(form: LoginForm): FieldErrors<LoginField> {
  const errors: FieldErrors<LoginField> = {};

  const u = first(required(form.username, tt("البريد الإلكتروني أو اسم المستخدم أو رقم الهاتف")));
  if (u) errors.username = u;

  const p = first(required(form.password, tt("كلمة المرور")));
  if (p) errors.password = p;

  return errors;
}
