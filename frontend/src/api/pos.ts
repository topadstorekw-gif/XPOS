import { request, requestHtml } from './client';
import { getSession } from '../auth/session';
import type { CashSessionSummary, CheckoutPayload, CheckoutResult, Customer, HeldOrderDto, HoldPayload, InvoiceFormat, LookupResult, PosSection, Product } from '../types/pos';
import type { SaleDetail } from '../types/sales';

const qs = (params: Record<string, string | number | boolean | undefined>) => {
  const s = new URLSearchParams(Object.entries(params).filter(([, v]) => v !== undefined && v !== '').map(([k, v]) => [k, String(v)])).toString();
  return s ? '?' + s : '';
};

/**
 * The branch the POS sells from = the branch a sale is booked to (POST /sales without branch_id → the user's own branch).
 * Branch users are pinned to it by the server. Owners / company managers would otherwise read the whole company
 * (stock summed over every branch, used devices of other branches or already sold), so their product queries send it.
 */
export const posBranchId = (): number | undefined => {
  const s = getSession();
  return s?.all_branches && s.branch ? s.branch.id : undefined;
};

/** The POS sells only the available stock: quantities reserved for repair tickets / app orders are left out. */
const sellable = (p: Product): Product => (p.available !== undefined ? { ...p, quantity: Math.max(p.available, 0) } : p);

export const posApi = {
  /** Paginated lists: `data` is the page's items (meta is ignored here). */
  /**
   * GET /products?search=&active_only=1&pos=1&per_page=200&branch_id= — one section of the grid:
   * used → condition=used&in_stock=1 (the branch's used devices still for sale), parts → spare_part=1.
   */
  products: (search: string, signal?: AbortSignal, section: PosSection = 'all') =>
    request<Product[]>('/products' + qs({
      search, active_only: 1, pos: 1, per_page: 200, branch_id: posBranchId(),
      spare_part: section === 'parts' ? 1 : undefined,
      condition: section === 'used' ? 'used' : undefined,
      in_stock: section === 'used' ? 1 : undefined,
    }), { signal }).then((r) => r.map(sellable)),

  /** GET /products?condition=used&in_stock=1&per_page=1 — does the branch have a used device for sale? (the «قسم المستعمل» chip) */
  hasUsed: (signal?: AbortSignal) =>
    request<Product[]>('/products' + qs({ active_only: 1, pos: 1, condition: 'used', in_stock: 1, per_page: 1, branch_id: posBranchId() }), { signal }).then((r) => r.length > 0),

  /** GET /products/lookup/{code}?branch_id= — full barcode / IMEI, or the last 4+ digits of an IMEI / serial in stock */
  lookup: (code: string) =>
    request<LookupResult>(`/products/lookup/${encodeURIComponent(code)}` + qs({ branch_id: posBranchId() })).then((r) => ('product' in r ? { ...r, product: sellable(r.product) } : r)),

  /** GET /imeis?product_id=&status=in_stock&search=&branch_id= — devices of a product in stock in the branch (IMEI picker) */
  stockImeis: (productId: number, search: string, signal?: AbortSignal) =>
    request<{ id: number; imei: string; imei2: string | null; serial: string | null }[]>('/imeis' + qs({ product_id: productId, status: 'in_stock', search, per_page: 20, branch_id: posBranchId() }), { signal }),

  /** GET /sales/last — my last invoice in this branch */
  lastSale: () => request<SaleDetail>('/sales/last'),

  /** POST /auth/manager-override → one-time token */
  managerOverride: (body: { username: string; password: string; reason: string; details?: Record<string, unknown> }) =>
    request<{ token: string; manager: { id: number; name: string }; expires_at: string }>('/auth/manager-override', { method: 'POST', body }),

  /** POST /cash-sessions/drawer-open { reason } — No-Sale (idempotent) */
  drawerOpen: (reason: string) => request<{ id: number; reason: string; created_at: string; user: { name: string } | null; branch: { name: string } | null }>('/cash-sessions/drawer-open', { method: 'POST', body: { reason } }),

  /** POST /pos/events — scanned item removed from the cart (anti-fraud) */
  event: (body: { type: 'scanned_item_removed' | 'cart_cleared'; product_id?: number; product?: string; imei?: string; quantity?: number }) =>
    request<{ count: number; alerted: boolean }>('/pos/events', { method: 'POST', body }),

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
