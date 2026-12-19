import type { OrderType, PaymentMethod } from './pos';

export type PaymentStatus = 'paid' | 'partial' | 'unpaid';
export type SaleSource = 'pos' | 'app';
export type SaleTab = 'all' | PaymentStatus;

/** GET /sales item */
export interface SaleRow {
  id: number;
  number: string;
  created_at: string;
  status: 'completed' | 'voided';
  payment_status: PaymentStatus;
  source: SaleSource;
  order_type: OrderType;
  total: number;
  paid_amount: number;
  due_amount: number;
  customer: { id: number; name: string; phone: string | null } | null;
  user: { id: number; name: string } | null;
  branch: { id: number; code: string; name: string } | null;
}

/** GET /sales envelope: data + meta */
export interface Page<T> {
  data: T[];
  meta: { current_page: number; per_page: number; total: number; last_page: number };
}

export interface SaleCounts {
  all: number;
  paid: number;
  unpaid: number;
  partial: number;
  voided: number;
  totals: { total: number; paid: number; due: number };
}

export interface SaleFilters {
  search: string;
  user_id: string;
  source: '' | SaleSource;
  from: string;
  to: string;
}

/** GET /sales/{id} */
export interface SaleDetail extends SaleRow {
  discount: number;
  subtotal: number;
  notes: string | null;
  delivery_address: string | null;
  void_reason: string | null;
  items: {
    id: number;
    product_id: number;
    quantity: number;
    unit_price: number;
    discount: number;
    line_total: number;
    product: { id: number; name: string; barcode: string | null };
    imei: { id: number; imei: string } | null;
  }[];
  payments: { id: number; method: PaymentMethod; amount: number; reference: string | null }[];
}

/** PUT /sales/{id} */
export interface SaleUpdatePayload {
  customer_id?: number | null;
  discount: number;
  edit_reason: string;
  items: { product_id: number; quantity?: number; imeis?: string[]; unit_price: number; discount?: number }[];
  payments: { method: PaymentMethod; amount: number }[];
}
