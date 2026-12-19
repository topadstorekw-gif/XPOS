/** Small, dependency-free validators. Each returns an error message or null. */

export const required = (v: string, label: string): string | null =>
  v.trim() === '' ? `يرجى إدخال ${label}` : null;

export const email = (v: string): string | null =>
  /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v.trim()) ? null : 'البريد الإلكتروني غير صحيح';

export const phone = (v: string): string | null =>
  /^\+?[0-9\s-]{6,20}$/.test(v.trim()) ? null : 'رقم الهاتف غير صحيح (أرقام فقط، 6 خانات على الأقل)';

export const minLength = (v: string, n: number, label: string): string | null =>
  v.length < n ? `${label} يجب أن تكون ${n} أحرف على الأقل` : null;

export const maxLength = (v: string, n: number, label: string): string | null =>
  v.trim().length > n ? `${label} طويل جداً (الحد ${n})` : null;

/** Runs rules in order and returns the first error. */
export const first = (...results: (string | null)[]): string | null => results.find((r) => r !== null) ?? null;
