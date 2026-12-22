import type { AppIconId } from '../lib/appIcons';
/** Returns & warranty, shifts, app orders, notifications, audit, settings, backups */
import type { RefundMethod } from '../lib/paymentMethods';

export type Condition = 'resellable' | 'inspection' | 'defective';
export type { RefundMethod };

export interface ReturnLookupRow {
  id: number; number: string; total: number; returned_total: number; due_amount: number; created_at: string;
  customer: { id: number; name: string; phone: string | null } | null; branch: { id: number; name: string } | null;
}

export interface ReturnableItem {
  id: number; product_id: number; quantity: number; returned_quantity: number; returnable: number;
  unit_price: number; discount: number; line_total: number;
  product: { id: number; name: string; barcode: string | null } | null;
  imei: { id: number; imei: string; status: string } | null;
}

export interface ReturnInvoice {
  invoice: {
    id: number; number: string; total: number; paid_amount: number; due_amount: number; returned_total: number; created_at: string;
    customer: { id: number; name: string; phone: string | null; balance: number } | null; branch: { id: number; name: string }; user: { id: number; name: string } | null;
    items: ReturnableItem[];
  };
  returns: SaleReturnRow[];
}

export interface SaleReturnRow {
  id: number; number: string; total: number; refund_method: RefundMethod; refund_amount: number; debt_reduced: number; reason: string; created_at: string;
  invoice?: { id: number; number: string } | null; customer?: { id: number; name: string; phone: string | null } | null;
  user?: { id: number; name: string } | null; branch?: { id: number; name: string } | null;
  items: { id: number; quantity: number; line_total: number; condition: Condition; product: { id: number; name: string } | null; imei: { id: number; imei: string } | null }[];
}

export interface PurchaseReturnRow {
  id: number; number: string; total: number; reason: string; created_at: string;
  supplier: { id: number; name: string } | null; invoice: { id: number; number: string } | null; user: { id: number; name: string } | null;
  items: { id: number; quantity: number; unit_cost: number; line_total: number; product: { id: number; name: string } | null; imei: { id: number; imei: string } | null }[];
}

export interface WarrantyCard {
  imei: { id: number; imei: string; imei2: string | null; serial: string | null; status: string };
  product: { id: number; name: string; warranty_period: number | null; warranty_unit: string | null; warranty_type: string | null } | null;
  customer: { id: number; name: string; phone: string | null } | null;
  sale: { sale?: { id?: number; number: string } | null; branch?: string; cashier?: string; date?: string } | null;
  sold_at: string | null;
  warranty: { has: boolean; until: string | null; days_left: number | null; active: boolean };
  service: 'maintenance' | 'defective' | 'replacement' | null;
  returns: { number: string; invoice: string; condition: Condition; reason: string; amount: number; by: string; at: string }[];
  history: { id: number; event: string; created_at: string; notes: string | null; user?: { name: string } | null; branch?: { name: string } | null }[];
}

export interface ShiftRow {
  id: number; branch_id: number; user_id: number; opened_at: string; closed_at: string | null; status: 'open' | 'closed';
  opening_cash: number; expected_cash: number | null; counted_cash: number | null; difference: number | null; notes: string | null;
  reviewed_at: string | null; review_notes: string | null;
  user?: { id: number; name: string } | null; branch?: { id: number; name: string } | null; reviewer?: { id: number; name: string } | null;
}

/** Movements of one non-cash method in a shift, signed as stored (money out is negative) — never part of the drawer */
export interface ShiftMethodRow {
  method: string; label: string;
  sales: number; receipts: number; returns: number; voids: number; repair_deposits: number; repair_refunds: number;
  expenses: number; suppliers: number; used: number; total: number;
}

export interface ShiftSummary {
  session: ShiftRow;
  by_method: Record<string, { total: number; count: number }>;
  breakdown: {
    sales_cash: number; sales_knet: number; sales_credit: number; invoices: number; sales_total: number;
    receipts_cash: number; receipts_knet: number; returns_cash: number; returns_knet: number; returns_total: number;
    voids: number; expenses: number; supplier_payments: number;
    /** قسم المستعمل: devices bought from customers (negative) */
    used_purchases?: number;
    /** قسم الصيانة: deposits on open tickets / refunded deposits (cancel) */
    repair_deposits?: number; repair_deposits_knet?: number; repair_refunds?: number; repair_refunds_knet?: number;
    /** No-Sale drawer opens in this shift (each with a reason) */
    drawer_opens?: number;
    /** every non-cash method with a movement in the shift (KNET included) */
    methods?: ShiftMethodRow[];
  };
  expected_cash: number;
}

export interface AppOrderRow {
  id: number; number: string; uuid: string; status: 'pending' | 'accepted' | 'rejected'; order_type: 'pickup' | 'delivery';
  customer_name: string | null; customer_phone: string | null; delivery_address: string | null; total: number; notes: string | null;
  reject_reason: string | null; created_at: string; decided_at: string | null;
  items: { product_id: number; name: string; quantity: number; unit_price: number; imeis: string[] }[];
  branch?: { id: number; name: string } | null; customer?: { id: number; name: string; phone: string | null } | null;
  invoice?: { id: number; number: string } | null; decider?: { id: number; name: string } | null;
}

export interface NotificationItem {
  key: string; type: 'low_stock' | 'supplier_due' | 'transfers' | 'app_orders' | 'shifts';
  severity: 'danger' | 'warning' | 'info'; title: string; body: string; link: string; at: string | null;
}
/** GET /home: today = null without reports.sales, shift = null without cash.open_close */
export interface HomeSummary {
  date: string;
  today: {
    net_sales: number; returns: number; invoices: number; yesterday_same_time: number; hour: number;
    hours: { hour: number; today: number; yesterday: number }[];
    methods: { method: string; label: string; total: number }[];
  } | null;
  shift: { open: boolean; opened_at: string | null } | null;
  attention: { key: string; icon: AppIconId; count: number; severity: 'danger' | 'warning' | 'info'; title: string; body: string | null; link: string }[];
}
export interface NotificationFeed {
  total: number; counts: Record<NotificationItem['type'], number>; items: NotificationItem[];
}

export interface AuditRow {
  id: number; action: string; subject_type: string | null; subject_id: number | null; ip_address: string | null; created_at: string;
  properties: { before?: unknown; after?: unknown; [k: string]: unknown } | null;
  user: { id: number; name: string } | null; branch: { id: number; name: string } | null;
}

export interface AppSettings {
  'company.currency': string; 'money.decimals': number; 'money.rounding': string; 'printer.width': string;
  'invoice.header': string; 'invoice.footer': string; 'invoice.terms': string; 'invoice.show_qr': boolean; 'invoice.default_format': '80mm' | 'a4';
  'pricing.target_margin'?: string;
  whatsapp: { driver: string; enabled: boolean };
}

export interface WhatsappRow {
  id: number; phone: string; status: string; attempts: number; provider: string; sale_invoice_id: number | null; created_at: string; sent_at: string | null;
  response: unknown;
}

export interface BackupRow {
  id: number; type: 'manual' | 'scheduled' | 'pre_restore' | 'restore' | 'pre_update'; status: 'success' | 'failed' | 'expired';
  size: number; tables: number; rows: number; files: number; message: string | null; created_at: string; user: { id: number; name: string } | null;
}

export interface UpdateInfo {
  current: string; latest: string; available: boolean; notes: string; published_at: string | null; size: number | null;
  pending_finish: boolean; writable: boolean;
}

/** GET /warranty?q= — quick lookup by customer phone or IMEI1 / IMEI2 / serial (full or last 4+) */
export interface WarrantyRow {
  /** sale line id, or 'r<ticket id>' for a repair */
  id: number | string;
  /** sale = a purchased product; repair = a delivered repair ticket (قسم الصيانة) */
  kind?: 'sale' | 'repair';
  ticket?: { id: number; number: string; issue: string; technician: string | null };
  product: { id: number | null; name: string; condition: 'new' | 'used' | null } | null;
  imei: { id: number | null; imei: string | null; imei2: string | null; serial: string | null; status: string | null } | null;
  invoice: { id: number; number: string } | null;
  purchased_at: string;
  branch: string | null;
  cashier: string | null;
  customer: { id: number; name: string; phone: string | null } | null;
  returned: boolean;
  warranty: { has: boolean; period: number | null; unit: 'days' | 'months' | null; type: string | null; source: 'sale' | 'product' | 'repair' | null; until: string | null; days_left: number | null; active: boolean; terms?: string | null };
}

/** POST /system/media/publish — new home-image version + purged caches. */
export interface MediaPublish { media_version: string; purged: { litespeed: boolean; cdn: 'purged' | 'failed' | 'not_configured' } }
