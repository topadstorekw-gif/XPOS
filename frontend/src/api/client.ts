import type { ApiFailure, ApiSuccess } from '../types/api';
import { clearSession, getToken } from '../auth/session';
import { lang } from '../i18n';
import { tt } from '../i18n';

const BASE_URL = (import.meta.env.VITE_API_URL as string | undefined) ?? '/api/v1';

/** Fired on every 423 LICENSE_LOCKED answer. The lock state lives only in memory and comes from the server. */
export const LICENSE_LOCK_EVENT = 'xpos:license-locked';

export interface LicenseLockDetail {
  reason: string;
  message: string;
}

/** Error thrown for any non-2xx response or network failure. */
export class ApiError extends Error {
  constructor(
    message: string,
    public readonly status: number,
    public readonly code: string,
    public readonly fieldErrors: Record<string, string> = {},
    public readonly context: Record<string, unknown> | null = null,
  ) {
    super(message);
  }

  get isLicense(): boolean {
    return this.isLocked || this.code.startsWith('license_');
  }

  get isLocked(): boolean {
    return this.status === 423 || this.code === 'LICENSE_LOCKED';
  }

  get isNetwork(): boolean {
    return this.status === 0;
  }
}

interface RequestOptions {
  method?: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';
  body?: unknown;
  auth?: boolean;
  signal?: AbortSignal;
  /** Stable key for one logical operation (e.g. one checkout). Generated automatically for sensitive creates. */
  idempotencyKey?: string;
}

/** Create calls that must never run twice (invoice, transfer, vouchers, returns, app orders...). */
const IDEMPOTENT = [/^\/sales$/, /^\/transfers$/, /^\/purchases$/, /^\/expenses$/, /^\/suppliers\/\d+\/payments$/, /^\/customers\/\d+\/receipts$/, /^\/sales\/\d+\/payments$/,
  /^\/returns\/(sales|purchases)$/, /^\/app-orders$/, /^\/app-orders\/\d+\/accept$/, /^\/used-devices$/, /^\/cash-sessions\/drawer-open$/, /^\/system\/media\/publish$/,
  /^\/repairs$/, /^\/repairs\/\d+\/(deposit|parts|deliver|cancel)$/, /^\/repairs\/\d+\/parts\/\d+\/scrap$/, /^\/repairs\/scraps\/\d+\/decide$/,
  /^\/stocktakes$/, /^\/stocktakes\/\d+\/(scan|submit|approve)$/];

export const newKey = () => (crypto.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(36).slice(2)}`);

export async function request<T>(path: string, opts: RequestOptions = {}): Promise<T> {
  return (await requestEnvelope<T>(path, opts)).data;
}

/** Same as request() but returns the whole success envelope (paginated lists carry `meta`). */
export async function requestEnvelope<T>(path: string, { method = 'GET', body, auth = true, signal, idempotencyKey }: RequestOptions = {}): Promise<ApiSuccess<T> & { meta?: unknown }> {
  const headers: Record<string, string> = { Accept: 'application/json', 'Accept-Language': lang };
  const idem = idempotencyKey ?? (method === 'POST' && IDEMPOTENT.some((r) => r.test(path.split('?')[0])) ? newKey() : undefined);
  if (idem) headers['Idempotency-Key'] = idem;
  const isForm = body instanceof FormData; // multipart (image upload): the browser sets the boundary
  if (body !== undefined && !isForm) headers['Content-Type'] = 'application/json';

  const token = auth ? getToken() : null;
  if (token) headers.Authorization = `Bearer ${token}`;

  let res: Response | undefined;
  // With an Idempotency-Key a lost answer is retried safely: the server replays instead of doing it twice
  for (let attempt = 0; attempt < (idem ? 2 : 1) && !res; attempt++) {
    try {
      res = await fetch(`${BASE_URL}${path}`, { method, headers, body: body === undefined ? undefined : isForm ? body : JSON.stringify(body), signal });
    } catch (e) {
      if ((e as Error).name === 'AbortError') throw e;
      if (attempt + 1 >= (idem ? 2 : 1)) throw new ApiError(tt("تعذر الاتصال بالخادم، تحقق من الإنترنت وحاول مرة أخرى"), 0, 'network_error');
      await new Promise((r) => setTimeout(r, 800));
    }
  }
  if (!res) throw new ApiError(tt("تعذر الاتصال بالخادم، تحقق من الإنترنت وحاول مرة أخرى"), 0, 'network_error');

  const json = (await res.json().catch(() => null)) as ApiSuccess<T> | ApiFailure | null;

  if (res.ok && json && json.success) {
    return json as ApiSuccess<T> & { meta?: unknown };
  }

  const error = toApiError(res.status, json as ApiFailure | null);
  // Expired / revoked token → back to login (never for the login call itself)
  if (res.status === 401 && token) {
    clearSession();
    if (!location.pathname.startsWith('/login')) location.assign('/login');
  }
  if (error.isLocked) {
    const reason = String((json as { reason?: unknown } | null)?.reason ?? 'license_locked');
    window.dispatchEvent(new CustomEvent<LicenseLockDetail>(LICENSE_LOCK_EVENT, { detail: { reason, message: error.message } }));
  }
  throw error;
}

/** Authenticated GET that returns an HTML document (printable invoices). Errors are parsed like request(). */
export async function requestHtml(path: string): Promise<string> {
  const token = getToken();
  let res: Response;
  try {
    res = await fetch(`${BASE_URL}${path}`, { headers: { Accept: 'text/html', 'Accept-Language': lang, ...(token ? { Authorization: `Bearer ${token}` } : {}) } });
  } catch {
    throw new ApiError(tt("تعذر الاتصال بالخادم، تحقق من الإنترنت وحاول مرة أخرى"), 0, 'network_error');
  }
  if (res.ok) return res.text();

  const json = (await res.json().catch(() => null)) as ApiFailure | null;
  const error = toApiError(res.status, json);
  if (error.isLocked) {
    const reason = String((json as { reason?: unknown } | null)?.reason ?? 'license_locked');
    window.dispatchEvent(new CustomEvent<LicenseLockDetail>(LICENSE_LOCK_EVENT, { detail: { reason, message: error.message } }));
  }
  throw error;
}

/** Authenticated GET of a file (invoice attachment) → Blob. */
export async function requestBlob(path: string): Promise<Blob> {
  const token = getToken();
  let res: Response;
  try {
    res = await fetch(`${BASE_URL}${path}`, { headers: { Accept: '*/*', 'Accept-Language': lang, ...(token ? { Authorization: `Bearer ${token}` } : {}) } });
  } catch {
    throw new ApiError(tt("تعذر الاتصال بالخادم، تحقق من الإنترنت وحاول مرة أخرى"), 0, 'network_error');
  }
  if (res.ok) return res.blob();
  const json = (await res.json().catch(() => null)) as ApiFailure | null;
  const error = toApiError(res.status, json);
  if (error.isLocked) {
    window.dispatchEvent(new CustomEvent<LicenseLockDetail>(LICENSE_LOCK_EVENT, { detail: { reason: String((json as { reason?: unknown } | null)?.reason ?? 'license_locked'), message: error.message } }));
  }
  throw error;
}

/**
 * Multipart upload with a progress callback (0–100): XMLHttpRequest, because fetch has no upload progress.
 * Always sends an Idempotency-Key, so a retry after a dropped connection never stores the file twice.
 */
export function uploadWithProgress<T>(path: string, form: FormData, onProgress: (pct: number) => void, idempotencyKey = newKey()): Promise<T> {
  return new Promise<T>((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    xhr.open('POST', `${BASE_URL}${path}`);
    xhr.setRequestHeader('Accept', 'application/json');
    xhr.setRequestHeader('Accept-Language', lang);
    xhr.setRequestHeader('Idempotency-Key', idempotencyKey);
    const token = getToken();
    if (token) xhr.setRequestHeader('Authorization', `Bearer ${token}`);
    xhr.upload.onprogress = (e) => { if (e.lengthComputable) onProgress(Math.round((e.loaded / e.total) * 100)); };
    xhr.onerror = () => reject(new ApiError(tt("تعذر الاتصال بالخادم، تحقق من الإنترنت وحاول مرة أخرى"), 0, 'network_error'));
    xhr.onload = () => {
      let json: (ApiSuccess<T> | ApiFailure) | null = null;
      try { json = JSON.parse(xhr.responseText); } catch { /* not JSON */ }
      if (xhr.status >= 200 && xhr.status < 300 && json && json.success) { onProgress(100); resolve((json as ApiSuccess<T>).data); return; }
      const error = toApiError(xhr.status, json as ApiFailure | null);
      if (error.isLocked) window.dispatchEvent(new CustomEvent<LicenseLockDetail>(LICENSE_LOCK_EVENT, { detail: { reason: 'license_locked', message: error.message } }));
      reject(error);
    };
    xhr.send(form);
  });
}

function toApiError(status: number, json: ApiFailure | null): ApiError {
  // Laravel validation: { errors: { field: ["msg"] } } → first message per field
  const fieldErrors: Record<string, string> = {};
  for (const [field, messages] of Object.entries(json?.errors ?? {})) {
    if (messages?.[0]) fieldErrors[field] = messages[0];
  }

  const fallback: Record<number, string> = {
    401: tt("انتهت الجلسة، يرجى تسجيل الدخول"),
    403: tt("ليس لديك صلاحية لتنفيذ هذه العملية"),
    404: tt("غير موجود"),
    409: tt("تعارض: البيانات تغيّرت أو العملية تمت مسبقاً — حدّث الصفحة"),
    423: tt("تم إيقاف النظام: يرجى التحقق من الترخيص أو إعادة ربط الـ API الرسمي"),
    426: tt("يجب تحديث التطبيق إلى آخر إصدار"),
    429: tt("محاولات كثيرة، انتظر دقيقة ثم حاول مرة أخرى"),
    500: tt("حدث خطأ في الخادم، حاول لاحقاً"),
  };

  return new ApiError(
    json?.message || fallback[status] || tt("حدث خطأ غير متوقع"),
    status,
    json?.error_code || (status === 429 ? 'too_many_requests' : 'http_' + status),
    fieldErrors,
    (json?.context as Record<string, unknown>) ?? null,
  );
}
