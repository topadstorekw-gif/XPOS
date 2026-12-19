import { request, requestHtml } from './client';
import type { CashSessionSummary, CheckoutPayload, CheckoutResult, Customer, HeldOrderDto, HoldPayload, InvoiceFormat, Product } from '../types/pos';

const qs = (params: Record<string, string | number | boolean | undefined>) =>
  '?' + new URLSearchParams(Object.entries(params).filter(([, v]) => v !== undefined && v !== '').map(([k, v]) => [k, String(v)])).toString();

export const posApi = {
  /** Paginated lists: `data` is the page's items (meta is ignored here). */
  /** GET /products?search=&active_only=1&per_page=200 */
  products: (search: string, signal?: AbortSignal) =>
    request<Product[]>('/products' + qs({ search, active_only: 1, per_page: 200 }), { signal }),

  /** GET /customers?search= */
  customers: (search: string, signal?: AbortSignal) =>
    request<Customer[]>('/customers' + qs({ search, per_page: 20 }), { signal }),

  /** POST /customers { name, phone? } */
  createCustomer: (body: { name: string; phone?: string }) => request<Customer>('/customers', { method: 'POST', body }),

  /** GET /cash-sessions/current → null when closed */
  cashSession: () => request<CashSessionSummary | null>('/cash-sessions/current'),

  /** POST /cash-sessions/open { opening_cash } */
  openCashSession: (opening_cash: number) => request<unknown>('/cash-sessions/open', { method: 'POST', body: { opening_cash } }),

  /** POST /sales (checkout) */
  checkout: (body: CheckoutPayload) => request<CheckoutResult>('/sales', { method: 'POST', body }),

  /** GET /sales/{id}/print?format=80mm|a4 → printable HTML */
  printInvoice: (id: number, format: InvoiceFormat) => requestHtml(`/sales/${id}/print?format=${format}`),

  /** POST /sales/{id}/whatsapp { phone, format } → queued message */
  sendWhatsapp: (id: number, phone: string, format: InvoiceFormat) =>
    request<{ id: number; status: string; phone: string }>(`/sales/${id}/whatsapp`, { method: 'POST', body: { phone, format } }),

  // ---- held (parked) orders, shared by the branch ----
  /** GET /held-orders */
  holds: () => request<HeldOrderDto[]>('/held-orders'),
  /** POST /held-orders (idempotent on uuid) */
  hold: (body: HoldPayload) => request<HeldOrderDto>('/held-orders', { method: 'POST', body }),
  /** POST /held-orders/{id}/resume — once only (409 if another device took it) */
  resumeHold: (id: number) => request<HeldOrderDto>(`/held-orders/${id}/resume`, { method: 'POST' }),
  /** POST /held-orders/{id}/cancel — kept on the server for audit */
  cancelHold: (id: number) => request<unknown>(`/held-orders/${id}/cancel`, { method: 'POST' }),
};
