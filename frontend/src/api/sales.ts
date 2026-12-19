import { request, requestEnvelope, requestHtml } from './client';
import type { InvoiceFormat } from '../types/pos';
import type { Page, SaleCounts, SaleDetail, SaleFilters, SalePaymentPayload, SaleRow, SaleTab, SaleUpdatePayload } from '../types/sales';

function query(f: SaleFilters, extra: Record<string, string | number> = {}): string {
  const p = new URLSearchParams();
  for (const [k, v] of Object.entries({ ...f, ...extra })) if (v !== '' && v !== undefined) p.set(k, String(v));
  const s = p.toString();
  return s ? '?' + s : '';
}

export const salesApi = {
  /** GET /sales?payment_status=&search=&user_id=&source=&from=&to=&page= */
  list: async (f: SaleFilters, tab: SaleTab, page: number, signal?: AbortSignal): Promise<Page<SaleRow>> => {
    const env = await requestEnvelope<SaleRow[]>('/sales' + query(f, { page, per_page: 20, ...(tab === 'all' ? {} : { payment_status: tab }) }), { signal });
    return { data: env.data, meta: env.meta as Page<SaleRow>['meta'] };
  },

  /** GET /sales/counts — tab badges + totals (same filters) */
  counts: (f: SaleFilters, signal?: AbortSignal) => request<SaleCounts>('/sales/counts' + query(f), { signal }),

  /** GET /sales/sellers — cashier filter options */
  sellers: () => request<{ id: number; name: string }[]>('/sales/sellers'),

  /** GET /sales/{id} */
  show: (id: number) => request<SaleDetail>(`/sales/${id}`),

  /** GET /sales/{id}/print?format= */
  document: (id: number, format: InvoiceFormat) => requestHtml(`/sales/${id}/print?format=${format}`),

  /** POST /sales/{id}/payments — receipts.create; one Idempotency-Key per payment (a retry is replayed, never paid twice) */
  pay: (id: number, body: SalePaymentPayload, idempotencyKey: string) =>
    request<{ receipt: { id: number; number: string; amount: number; method: string }; sale: SaleDetail }>(`/sales/${id}/payments`, { method: 'POST', body, idempotencyKey }),

  /** POST /sales/{id}/whatsapp */
  whatsapp: (id: number, phone: string, format: InvoiceFormat) =>
    request<unknown>(`/sales/${id}/whatsapp`, { method: 'POST', body: { phone, format } }),

  /** PUT /sales/{id} — sales.update (owner / company manager / branch manager) */
  update: (id: number, body: SaleUpdatePayload) => request<SaleDetail>(`/sales/${id}`, { method: 'PUT', body }),

  /** DELETE /sales/{id} — sales.void: reverses the effects, keeps the invoice as "voided" (nothing is deleted) */
  void: (id: number, reason: string) => request<unknown>(`/sales/${id}`, { method: 'DELETE', body: { reason } }),
};
