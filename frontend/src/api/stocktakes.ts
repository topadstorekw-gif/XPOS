import { request, requestEnvelope, requestHtml } from './client';
import type { Page } from '../types/sales';
import type {
  Stocktake, StocktakeDevice, StocktakeDeviceFilter, StocktakeItem, StocktakeItemFilter, StocktakeScan, StocktakeStart, StocktakeStatus, StocktakeStep,
} from '../types/stocktake';

const q = (p: Record<string, string | number | undefined>) => {
  const s = new URLSearchParams(Object.entries(p).filter(([, v]) => v !== undefined && v !== '').map(([k, v]) => [k, String(v)])).toString();
  return s ? '?' + s : '';
};
const list = async <T>(path: string, signal?: AbortSignal): Promise<Page<T>> => {
  const e = await requestEnvelope<T[]>(path, { signal });
  return { data: e.data, meta: e.meta as Page<T>['meta'] };
};

export interface StocktakeFilter { status?: StocktakeStatus | ''; branch_id?: number }

export const stocktakesApi = {
  /** GET /stocktakes?branch_id=&status=&page= */
  list: (f: StocktakeFilter, page: number, signal?: AbortSignal) => list<Stocktake>('/stocktakes' + q({ ...f, page, per_page: 24 }), signal),
  categories: () => request<{ id: number; name: string }[]>('/stocktakes/categories'),
  /** POST /stocktakes — snapshot of the branch stock; 409 stocktake_open while another one is open in the branch */
  start: (body: StocktakeStart, idempotencyKey: string) => request<Stocktake>('/stocktakes', { method: 'POST', body, idempotencyKey }),
  show: (id: number, signal?: AbortSignal) => request<Stocktake>(`/stocktakes/${id}`, { signal }),
  items: (id: number, f: { filter: StocktakeItemFilter; search?: string }, page: number, signal?: AbortSignal, perPage = 24) =>
    list<StocktakeItem>(`/stocktakes/${id}/items` + q({ ...f, page, per_page: perPage }), signal),
  devices: (id: number, f: { filter: StocktakeDeviceFilter; search?: string }, page: number, signal?: AbortSignal, perPage = 24) =>
    list<StocktakeDevice>(`/stocktakes/${id}/devices` + q({ ...f, page, per_page: perPage }), signal),
  /** One scan. The key belongs to the scan, not to the call: sending it again (the same body) never counts it twice. */
  scan: (id: number, body: { code: string; quantity: number; counted_at?: string }, idempotencyKey: string, signal?: AbortSignal) =>
    request<StocktakeScan>(`/stocktakes/${id}/scan`, { method: 'POST', body, idempotencyKey, signal }),
  /** The total counted by hand (null = back to not counted); `relative` = it corrects the running count (−, +, undo), not a fresh count */
  setCount: (id: number, itemId: number, body: { counted_qty: number | null; relative?: boolean; counted_at?: string }, signal?: AbortSignal) =>
    request<StocktakeStep>(`/stocktakes/${id}/items/${itemId}`, { method: 'PUT', body, signal }),
  removeDevice: (id: number, deviceId: number, signal?: AbortSignal) => request<StocktakeStep>(`/stocktakes/${id}/devices/${deviceId}`, { method: 'DELETE', signal }),
  submit: (id: number, idempotencyKey: string) => request<Stocktake>(`/stocktakes/${id}/submit`, { method: 'POST', idempotencyKey }),
  reopen: (id: number) => request<Stocktake>(`/stocktakes/${id}/reopen`, { method: 'POST' }),
  approve: (id: number, body: { uncounted_as_zero: boolean; notes?: string }, idempotencyKey: string) =>
    request<Stocktake>(`/stocktakes/${id}/approve`, { method: 'POST', body, idempotencyKey }),
  cancel: (id: number, reason: string) => request<Stocktake>(`/stocktakes/${id}/cancel`, { method: 'POST', body: { reason } }),
  print: (id: number) => requestHtml(`/stocktakes/${id}/print`),
  /** PATCH /imeis/{id}/status — a device lost in an earlier stocktake was found: back in stock (inventory.adjust) */
  deviceFound: (imeiId: number, notes: string) => request<unknown>(`/imeis/${imeiId}/status`, { method: 'PATCH', body: { status: 'in_stock', notes } }),
};
