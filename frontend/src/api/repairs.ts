import { request, requestEnvelope, requestHtml } from './client';
import type { PaymentMethod } from '../lib/paymentMethods';
import type { Page } from '../types/sales';
import type { RepairCounts, RepairMeta, RepairQuote, RepairReport, RepairRow, RepairStatus, RepairTicket, ScrapRow, ScrapStatus } from '../types/repairs';

const q = (p: Record<string, string | number | boolean | undefined | null>) => {
  const s = new URLSearchParams(Object.entries(p).filter(([, v]) => v !== undefined && v !== null && v !== '' && v !== false).map(([k, v]) => [k, String(v)])).toString();
  return s ? '?' + s : '';
};

export type RepairListFilter = { status?: RepairStatus | 'open' | ''; search?: string; technician_id?: number | ''; mine?: boolean };

export const repairsApi = {
  /** GET /repairs?status=&search=&technician_id=&page= (+ meta.counts) */
  list: async (f: RepairListFilter, page: number, signal?: AbortSignal): Promise<Page<RepairRow> & { counts: RepairCounts }> => {
    const e = await requestEnvelope<RepairRow[]>('/repairs' + q({ ...f, page, per_page: 24 }), { signal });
    const meta = e.meta as Page<RepairRow>['meta'] & { counts: RepairCounts };
    return { data: e.data, meta, counts: meta.counts };
  },
  meta: () => request<RepairMeta>('/repairs/meta'),
  show: (id: number, signal?: AbortSignal) => request<RepairTicket>(`/repairs/${id}`, { signal }),
  /** POST /repairs (multipart; Idempotency-Key added by the client) */
  create: (form: FormData) => request<RepairTicket>('/repairs', { method: 'POST', body: form }),
  update: (id: number, body: Record<string, unknown> | FormData) => request<RepairTicket>(`/repairs/${id}`, body instanceof FormData ? { method: 'POST', body } : { method: 'PUT', body }),
  status: (id: number, status: RepairStatus, note?: string) => request<RepairTicket>(`/repairs/${id}/status`, { method: 'POST', body: { status, note } }),
  quote: (id: number, lang?: 'ar' | 'en') => request<RepairQuote>(`/repairs/${id}/quote`, { method: 'POST', body: { lang } }),
  deposit: (id: number, amount: number, method: PaymentMethod, reference?: string) => request<RepairTicket>(`/repairs/${id}/deposit`, { method: 'POST', body: { amount, method, reference } }),
  addPart: (id: number, body: { product_id: number; quantity: number; unit_price?: number; override_token?: string }) =>
    request<RepairTicket>(`/repairs/${id}/parts`, { method: 'POST', body }),
  updatePart: (id: number, partId: number, unit_price: number, override_token?: string) =>
    request<RepairTicket>(`/repairs/${id}/parts/${partId}`, { method: 'PUT', body: { unit_price, override_token } }),
  removePart: (id: number, partId: number) => request<RepairTicket>(`/repairs/${id}/parts/${partId}`, { method: 'DELETE' }),
  scrap: (id: number, partId: number, quantity: number, reason: string) => request<RepairTicket>(`/repairs/${id}/parts/${partId}/scrap`, { method: 'POST', body: { quantity, reason } }),
  scraps: async (status: ScrapStatus | '', page: number, signal?: AbortSignal): Promise<Page<ScrapRow>> => {
    const e = await requestEnvelope<ScrapRow[]>('/repairs/scraps' + q({ status, page, per_page: 30 }), { signal });
    return { data: e.data, meta: e.meta as Page<ScrapRow>['meta'] };
  },
  decideScrap: (scrapId: number, approve: boolean, notes?: string) => request<{ id: number; status: ScrapStatus }>(`/repairs/scraps/${scrapId}/decide`, { method: 'POST', body: { approve, notes } }),
  deliver: (id: number, body: { payments: { method: PaymentMethod; amount: number; reference?: string }[]; warranty_days: number | null; warranty_terms?: string; notes?: string }, idempotencyKey: string) =>
    request<RepairTicket>(`/repairs/${id}/deliver`, { method: 'POST', body, idempotencyKey }),
  cancel: (id: number, reason: string, refund_deposit: boolean) => request<RepairTicket>(`/repairs/${id}/cancel`, { method: 'POST', body: { reason, refund_deposit } }),
  print: (id: number) => requestHtml(`/repairs/${id}/print`),
  report: (f: { from?: string; to?: string; branch_id?: number | ''; user_id?: number | ''; technician_id?: number | '' }) => request<RepairReport>('/reports/repairs' + q(f)),
};
