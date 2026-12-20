import { tt } from '../i18n';
/** Small, dependency-free validators. Each returns an error message or null. */

export const required = (v: string, label: string): string | null =>
  v.trim() === '' ? tt("يرجى إدخال {0}", label) : null;

export const email = (v: string): string | null =>
  /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v.trim()) ? null : tt("البريد الإلكتروني غير صحيح");

export const phone = (v: string): string | null =>
  /^\+?[0-9\s-]{6,20}$/.test(v.trim()) ? null : tt("رقم الهاتف غير صحيح (أرقام فقط، 6 خانات على الأقل)");

export const minLength = (v: string, n: number, label: string): string | null =>
  v.length < n ? tt("{0} يجب أن تكون {1} أحرف على الأقل", label, n) : null;

export const maxLength = (v: string, n: number, label: string): string | null =>
  v.trim().length > n ? tt("{0} طويل جداً (الحد {1})", label, n) : null;

/** Runs rules in order and returns the first error. */
export const first = (...results: (string | null)[]): string | null => results.find((r) => r !== null) ?? null;
