import { request, requestEnvelope } from './client';
import type { Page } from '../types/sales';
import type { UsedCounts, UsedDevice, UsedState } from '../types/used';

const q = (p: Record<string, string | number | undefined>) => {
  const s = new URLSearchParams(Object.entries(p).filter(([, v]) => v !== undefined && v !== '').map(([k, v]) => [k, String(v)])).toString();
  return s ? '?' + s : '';
};

/** branch_id: owners / company managers pick a branch (omitted = the whole company); branch users are pinned to theirs by the server. */
export interface UsedFilter { status?: UsedState | ''; search?: string; branch_id?: number }

export const usedApi = {
  /** GET /used-devices?status=&search=&branch_id=&page= */
  list: async (f: UsedFilter, page: number, signal?: AbortSignal): Promise<Page<UsedDevice>> => {
    const e = await requestEnvelope<UsedDevice[]>('/used-devices' + q({ status: f.status, search: f.search, branch_id: f.branch_id, page, per_page: 24 }), { signal });
    return { data: e.data, meta: e.meta as Page<UsedDevice>['meta'] };
  },
  /** GET /used-devices/counts?search=&branch_id= — status chips + capital, same scope as the list */
  counts: (f: Omit<UsedFilter, 'status'>, signal?: AbortSignal) => request<UsedCounts>('/used-devices/counts' + q({ search: f.search, branch_id: f.branch_id }), { signal }),
  /** POST /used-devices (multipart; Idempotency-Key added by the client) */
  create: (form: FormData) => request<UsedDevice>('/used-devices', { method: 'POST', body: form }),
  update: (id: number, body: Partial<{ name: string; sale_price: number; ram: string | null; source: string | null; inspection_notes: string | null; seller_name: string; seller_phone: string | null }>) =>
    request<UsedDevice>(`/used-devices/${id}`, { method: 'PUT', body }),
};
