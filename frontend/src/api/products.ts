import { request, requestEnvelope, requestHtml } from './client';
import type { CatalogProduct, DeviceRow, ImeiTrace, ProductFilters, ProductSummary, Ref } from '../types/products';
import type { Page } from '../types/sales';

const qs = (params: Record<string, string | number | undefined>) => {
  const s = new URLSearchParams(Object.entries(params).filter(([, v]) => v !== undefined && v !== '').map(([k, v]) => [k, String(v)])).toString();
  return s ? '?' + s : '';
};

export const productsApi = {
  /** GET /products?search=&category_id=&brand_id=&stock=&status=&page= */
  list: async (f: ProductFilters, page: number, signal?: AbortSignal): Promise<Page<CatalogProduct>> => {
    const env = await requestEnvelope<CatalogProduct[]>('/products' + qs({ ...f, page, per_page: 24 }), { signal });
    return { data: env.data, meta: env.meta as Page<CatalogProduct>['meta'] };
  },
  /** GET /products/summary (status + stock counts) */
  summary: (f: ProductFilters, signal?: AbortSignal) =>
    request<ProductSummary>('/products/summary' + qs({ ...f }), { signal }),
  show: (id: number) => request<CatalogProduct>(`/products/${id}`),
  /** POST /products (multipart) */
  create: (form: FormData) => request<{ product: CatalogProduct; purchase: { id: number; number: string } | null }>('/products', { method: 'POST', body: form }),
  /** POST /products/{id} (multipart update) */
  update: (id: number, form: FormData) => request<{ product: CatalogProduct; purchase: { id: number; number: string } | null }>(`/products/${id}`, { method: 'POST', body: form }),
  /** PATCH /products/{id}/status — شغال / واقف */
  setStatus: (id: number, is_active: boolean) => request<{ id: number; is_active: boolean }>(`/products/${id}/status`, { method: 'PATCH', body: { is_active } }),
  categories: () => request<Ref[]>('/categories?active_only=1'),
  addCategory: (name: string) => request<Ref>('/categories', { method: 'POST', body: { name } }),
  brands: () => request<Ref[]>('/brands'),
  addBrand: (name: string) => request<Ref>('/brands', { method: 'POST', body: { name } }),
  suppliers: () => request<Ref[]>('/suppliers?per_page=200'),
  /** GET /imeis/{imei}/history */
  trace: (imei: string) => request<ImeiTrace>(`/imeis/${encodeURIComponent(imei)}/history`),
  /** GET /imeis?status=in_stock — devices in stock (one product, or all of them) with the total count */
  devices: async (f: { product_id?: number; search?: string; per_page?: number }, signal?: AbortSignal) => {
    const env = await requestEnvelope<DeviceRow[]>('/imeis' + qs({ status: 'in_stock', ...f }), { signal });
    return { rows: env.data, total: (env.meta as { total?: number } | undefined)?.total ?? env.data.length };
  },
  /** GET /imeis/labels — printable carton labels (IMEI1 + IMEI2 barcodes) */
  labels: (by: { ids?: number[]; purchase_id?: number; imei?: string }, size: '50x30' | 'a4') => {
    const p = new URLSearchParams({ size });
    (by.ids ?? []).forEach((id) => p.append('ids[]', String(id)));
    if (by.purchase_id) p.set('purchase_id', String(by.purchase_id));
    if (by.imei) p.set('imei', by.imei);
    return requestHtml(`/imeis/labels?${p.toString()}`);
  },
};
