import { request, requestEnvelope } from './client';
import type { Page } from '../types/sales';
import type { UsedCounts, UsedDevice, UsedState } from '../types/used';

const q = (p: Record<string, string | number | undefined>) => {
  const s = new URLSearchParams(Object.entries(p).filter(([, v]) => v !== undefined && v !== '').map(([k, v]) => [k, String(v)])).toString();
  return s ? '?' + s : '';
};

export const usedApi = {
  /** GET /used-devices?status=&search=&page= */
  list: async (f: { status?: UsedState | ''; search?: string }, page: number, signal?: AbortSignal): Promise<Page<UsedDevice>> => {
    const e = await requestEnvelope<UsedDevice[]>('/used-devices' + q({ status: f.status, search: f.search, page, per_page: 24 }), { signal });
    return { data: e.data, meta: e.meta as Page<UsedDevice>['meta'] };
  },
  counts: (search: string, signal?: AbortSignal) => request<UsedCounts>('/used-devices/counts' + q({ search }), { signal }),
  /** POST /used-devices (multipart; Idempotency-Key added by the client) */
  create: (form: FormData) => request<UsedDevice>('/used-devices', { method: 'POST', body: form }),
  update: (id: number, body: Partial<{ name: string; sale_price: number; ram: string | null; source: string | null; inspection_notes: string | null; seller_name: string; seller_phone: string | null }>) =>
    request<UsedDevice>(`/used-devices/${id}`, { method: 'PUT', body }),
};
