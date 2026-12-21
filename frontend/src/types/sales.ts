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
export interface SaleDetail extends Omit<SaleRow, 'customer' | 'branch'> {
  customer: { id: number; name: string; phone: string | null; address: string | null; balance: number } | null;
  branch: { id: number; code: string; name: string; phone: string | null; address: string | null } | null;
  /** link of the printable invoice page (/i/{token}); add ?f=80mm|a4 */
  public_url: string;
  /** customer phone in international digits for wa.me (null without a phone) */
  whatsapp_phone: string | null;
  /** later payments of the due (receipt vouchers allocated to this invoice) */
  collections: { number: string; method: PaymentMethod; amount: number; reference?: string | null; created_at: string }[];
  voided_by?: { id: number; name: string } | null;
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
    product: { id: number; name: string; barcode: string | null; condition?: 'new' | 'used' };
    imei: { id: number; imei: string; imei2?: string | null; serial?: string | null } | null;
    /** warranty chosen at sale: null = the product's default warranty, 0 = none */
    warranty_days?: number | null;
    warranty_until?: string | null;
    /** warranty terms printed on the receipt (only with a warranty) */
    warranty_terms?: string | null;
  }[];
  payments: { id: number; method: PaymentMethod; amount: number; reference: string | null; created_at?: string }[];
}

/** POST /sales/{id}/payments — pay (part of) the due of one invoice */
export interface SalePaymentPayload {
  amount: number;
  method: PaymentMethod;
  reference?: string;
}

/**
 * PUT /sales/{id}. Per line, warranty_days / warranty_terms left out = a line already on the invoice keeps
 * the warranty chosen at sale (days, end date, terms); sent (even null) = replaced, as at checkout.
 */
export interface SaleUpdatePayload {
  customer_id?: number | null;
  discount: number;
  edit_reason: string;
  items: {
    product_id: number; quantity?: number; imeis?: string[]; unit_price: number; discount?: number;
    warranty_days?: number | null; warranty_terms?: string | null;
  }[];
  payments: { method: PaymentMethod; amount: number; reference?: string }[];
}
