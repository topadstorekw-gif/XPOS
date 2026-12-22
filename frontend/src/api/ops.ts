import { request, requestBlob, requestEnvelope } from './client';
import { qs } from './admin';
import type { PaymentMethod } from '../lib/paymentMethods';
import type { Page } from '../types/sales';
import type {
  MediaPublish,
  AppOrderRow, AppSettings, AuditRow, BackupRow, Condition, HomeSummary, NotificationFeed, PurchaseReturnRow, RefundMethod, ReturnInvoice, ReturnLookupRow,
  SaleReturnRow, ShiftRow, ShiftSummary, UpdateInfo, WarrantyCard, WarrantyRow, WhatsappRow,
} from '../types/ops';

type Meta = Page<unknown>['meta'];
const page = async <T, X = object>(path: string): Promise<Page<T> & { extra: X }> => {
  const e = await requestEnvelope<T[]>(path);
  return { data: e.data, meta: e.meta as Meta, extra: e.meta as X };
};

export const returnsApi = {
  lookup: (q: string) => request<ReturnLookupRow[]>('/returns/lookup' + qs({ q })),
  invoice: (id: number) => request<ReturnInvoice>(`/returns/invoice/${id}`),
  createSale: (b: { sale_invoice_id: number; refund_method: RefundMethod; reason: string; notes?: string; items: { sale_item_id: number; quantity?: number; condition: Condition }[] }) =>
    request<SaleReturnRow>('/returns/sales', { method: 'POST', body: b }),
  sales: (f: { search?: string; from?: string; to?: string }, p = 1) =>
    page<SaleReturnRow, { count: number; sum: number; refunded: number }>('/returns/sales' + qs({ ...f, page: p, per_page: 20 })),
  purchases: (p = 1) => page<PurchaseReturnRow>('/returns/purchases' + qs({ page: p, per_page: 20 })),
  createPurchase: (b: { supplier_id: number; purchase_invoice_id?: number; branch_id?: number; reason: string; notes?: string; items: { product_id: number; quantity?: number; imeis?: string[] }[] }) =>
    request<PurchaseReturnRow>('/returns/purchases', { method: 'POST', body: b }),
  warranty: (imei: string) => request<WarrantyCard>(`/warranty/${encodeURIComponent(imei)}`),
  /** GET /warranty?q= — phone or IMEI / serial (full or last 4+) */
  warrantySearch: (q: string) => request<WarrantyRow[]>('/warranty' + qs({ q })),
};

/** GET /home — today, the user's shift and what needs attention (each block by permission) */
export const homeApi = {
  get: (branch_id?: string, signal?: AbortSignal) => request<HomeSummary>('/home' + qs({ branch_id }), { signal }),
};

export const shiftsApi = {
  current: (branchId?: number) => request<ShiftSummary | null>('/cash-sessions/current' + qs({ branch_id: branchId })),
  open: (opening_cash: number, branch_id?: number, notes?: string) => request<ShiftRow>('/cash-sessions/open', { method: 'POST', body: { opening_cash, branch_id, notes } }),
  close: (id: number, counted_cash: number, notes?: string) => request<ShiftRow>(`/cash-sessions/${id}/close`, { method: 'POST', body: { counted_cash, notes } }),
  show: (id: number) => request<ShiftSummary>(`/cash-sessions/${id}`),
  list: (f: { review?: string; status?: string; from?: string; to?: string; branch_id?: string }, p = 1) => page<ShiftRow>('/cash-sessions' + qs({ ...f, page: p, per_page: 20 })),
  review: (id: number, notes?: string) => request<ShiftRow>(`/cash-sessions/${id}/review`, { method: 'POST', body: { notes } }),
};

export const appOrdersApi = {
  list: (f: { status?: string; search?: string }, p = 1) =>
    page<AppOrderRow, { counts: Record<'pending' | 'accepted' | 'rejected', number> }>('/app-orders' + qs({ ...f, page: p, per_page: 20 })),
  accept: (id: number, payments: { method: PaymentMethod; amount: number; reference?: string }[]) => request<AppOrderRow>(`/app-orders/${id}/accept`, { method: 'POST', body: { payments } }),
  reject: (id: number, reason: string) => request<AppOrderRow>(`/app-orders/${id}/reject`, { method: 'POST', body: { reason } }),
};

export const notificationsApi = { feed: () => request<NotificationFeed>('/notifications') };

export const auditApi = {
  list: (f: { action?: string; from?: string; to?: string; search?: string; scope?: string }, p = 1) => page<AuditRow>('/audit-logs' + qs({ ...f, page: p, per_page: 30 })),
  actions: () => request<Record<string, string>>('/audit-logs/actions'),
};

export const settingsApi = {
  get: () => request<AppSettings>('/settings'),
  save: (b: Record<string, Record<string, string | boolean>>) => request<AppSettings>('/settings', { method: 'PUT', body: b }),
  whatsapp: (status: string, p = 1) => page<WhatsappRow>('/whatsapp/messages' + qs({ status, page: p, per_page: 20 })),
  retryWhatsapp: (id: number) => request<WhatsappRow>(`/whatsapp/messages/${id}/retry`, { method: 'POST' }),
  backups: (p = 1) => page<BackupRow>('/backups' + qs({ page: p, per_page: 20 })),
  createBackup: () => request<BackupRow>('/backups', { method: 'POST' }),
  downloadBackup: (id: number) => requestBlob(`/backups/${id}/download`),
  restore: (body: FormData) => request<BackupRow>('/backups/restore', { method: 'POST', body }),
  updateInfo: () => request<UpdateInfo>('/system/update'),
  applyUpdate: () => request<{ from: string; to: string; files: number; backup_id: number }>('/system/update', { method: 'POST', body: { confirm: 'UPDATE' } }),
  finishUpdate: () => request<{ version: string; media?: MediaPublish }>('/system/update/finish', { method: 'POST' }),
  publishMedia: () => request<MediaPublish>('/system/media/publish', { method: 'POST' }),
};
