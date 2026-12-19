import { request, requestEnvelope, requestHtml } from './client';
import type {
  CustomerDevice, CustomerInvoice, CustomerPayload, CustomerProduct, CustomerProfile, CustomerRecord,
  CustomerReturn, CustomerRow, CustomerSummary, CustomerTab, ReceiptPayload, Statement,
} from '../types/customers';
import type { Page } from '../types/sales';

const qs = (params: Record<string, string | number | undefined>) => {
  const s = new URLSearchParams(Object.entries(params).filter(([, v]) => v !== undefined && v !== '').map(([k, v]) => [k, String(v)])).toString();
  return s ? '?' + s : '';
};

type Meta = Page<unknown>['meta'];

export const customersApi = {
  /** GET /customers?search=&debt=&page= */
  list: async (search: string, tab: CustomerTab, page: number, signal?: AbortSignal): Promise<Page<CustomerRow>> => {
    const env = await requestEnvelope<CustomerRow[]>('/customers' + qs({ search, debt: tab === 'all' ? undefined : tab, page, per_page: 20 }), { signal });
    return { data: env.data, meta: env.meta as Meta };
  },
  /** GET /customers/summary?search= — KPI strip + tab counts */
  summary: (search: string, signal?: AbortSignal) => request<CustomerSummary>('/customers/summary' + qs({ search }), { signal }),
  /** GET /customers/{id} */
  profile: (id: number) => request<CustomerProfile>(`/customers/${id}`),
  /** POST /customers */
  create: (body: CustomerPayload) => request<CustomerRecord>('/customers', { method: 'POST', body }),
  /** PUT /customers/{id} */
  update: (id: number, body: Partial<CustomerPayload>) => request<CustomerRecord>(`/customers/${id}`, { method: 'PUT', body }),
  /** GET /customers/{id}/invoices?page= */
  invoices: async (id: number, page: number): Promise<Page<CustomerInvoice>> => {
    const env = await requestEnvelope<CustomerInvoice[]>(`/customers/${id}/invoices` + qs({ page, per_page: 15 }));
    return { data: env.data, meta: env.meta as Meta };
  },
  products: (id: number) => request<CustomerProduct[]>(`/customers/${id}/products`),
  devices: (id: number) => request<CustomerDevice[]>(`/customers/${id}/imeis`),
  returns: (id: number) => request<CustomerReturn[]>(`/customers/${id}/returns`),
  /** GET /customers/{id}/statement?from=&to= */
  statement: (id: number, from: string, to: string) => request<Statement>(`/customers/${id}/statement` + qs({ from, to })),
  /** GET /customers/{id}/statement/print → A4 HTML */
  statementHtml: (id: number, from: string, to: string) => requestHtml(`/customers/${id}/statement/print` + qs({ from, to })),
  /** POST /customers/{id}/receipts (سند قبض) */
  collect: (id: number, body: ReceiptPayload) =>
    request<{ receipt: { id: number; number: string; amount: number }; customer_balance: number }>(`/customers/${id}/receipts`, { method: 'POST', body }),
};
