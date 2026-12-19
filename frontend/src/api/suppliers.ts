import { request, requestBlob, requestEnvelope } from './client';
import type { Page } from '../types/sales';
import type {
  BalanceFilter, ImeiMatch, PurchaseDetail, PurchaseRow, SupplierDevice, SupplierPayload, SupplierProductRow,
  SupplierProfile, SupplierRow, SupplierStatement, SupplierStatus, SupplierSummary, VoucherPayload,
} from '../types/suppliers';

const qs = (params: Record<string, string | number | undefined>) => {
  const s = new URLSearchParams(Object.entries(params).filter(([, v]) => v !== undefined && v !== '').map(([k, v]) => [k, String(v)])).toString();
  return s ? '?' + s : '';
};
type Meta = Page<unknown>['meta'];

export const suppliersApi = {
  /** GET /suppliers?search=(name|phone|IMEI)&status=&balance=&page= */
  list: async (f: { search: string; status: SupplierStatus; balance: BalanceFilter }, page: number, signal?: AbortSignal) => {
    const env = await requestEnvelope<SupplierRow[]>('/suppliers' + qs({ ...f, page, per_page: 20 }), { signal });
    return { data: env.data, meta: env.meta as Meta, imei_match: (env as unknown as { imei_match: ImeiMatch | null }).imei_match };
  },
  all: () => request<SupplierRow[]>('/suppliers?per_page=200&status=active'),
  summary: (signal?: AbortSignal) => request<SupplierSummary>('/suppliers/summary', { signal }),
  show: (id: number) => request<SupplierProfile>(`/suppliers/${id}`),
  create: (body: SupplierPayload) => request<SupplierRow>('/suppliers', { method: 'POST', body }),
  update: (id: number, body: Partial<SupplierPayload>) => request<SupplierRow>(`/suppliers/${id}`, { method: 'PUT', body }),
  /** PATCH /suppliers/{id}/status — شغال / موقوف */
  setStatus: (id: number, is_active: boolean) => request<SupplierRow>(`/suppliers/${id}/status`, { method: 'PATCH', body: { is_active } }),
  /** DELETE /suppliers/{id} — blocked when invoices / movements exist */
  remove: (id: number) => request<null>(`/suppliers/${id}`, { method: 'DELETE' }),
  statement: (id: number, from: string, to: string) => request<SupplierStatement>(`/suppliers/${id}/statement` + qs({ from, to })),
  invoices: async (id: number, page: number): Promise<Page<PurchaseRow>> => {
    const env = await requestEnvelope<PurchaseRow[]>(`/suppliers/${id}/invoices` + qs({ page, per_page: 15 }));
    return { data: env.data, meta: env.meta as Meta };
  },
  products: (id: number, search: string) => request<SupplierProductRow[]>(`/suppliers/${id}/products` + qs({ search })),
  devices: async (id: number, search: string, page: number): Promise<Page<SupplierDevice>> => {
    const env = await requestEnvelope<SupplierDevice[]>(`/suppliers/${id}/devices` + qs({ search, page, per_page: 30 }));
    return { data: env.data, meta: env.meta as Meta };
  },
  /** POST /suppliers/{id}/payments — سند صرف / سند قبض */
  voucher: (id: number, body: VoucherPayload) =>
    request<{ voucher: { id: number; number: string; amount: number }; supplier: SupplierRow }>(`/suppliers/${id}/payments`, { method: 'POST', body }),
};

export const purchasesApi = {
  list: async (f: { search: string; payment_status: string; status: string; supplier_id?: string }, page: number, signal?: AbortSignal): Promise<Page<PurchaseRow>> => {
    const env = await requestEnvelope<PurchaseRow[]>('/purchases' + qs({ ...f, page, per_page: 20 }), { signal });
    return { data: env.data, meta: env.meta as Meta };
  },
  show: (id: number) => request<PurchaseDetail>(`/purchases/${id}`),
  /** POST /purchases (multipart: items JSON + attachment) — حفظ واعتماد */
  create: (form: FormData) => request<PurchaseDetail>('/purchases', { method: 'POST', body: form }),
  cancel: (id: number, reason: string) => request<PurchaseRow>(`/purchases/${id}/cancel`, { method: 'POST', body: { reason } }),
  attachment: (id: number) => requestBlob(`/purchases/${id}/attachment`),
  branches: () => request<{ id: number; name: string; code: string }[]>('/branches'),
};
