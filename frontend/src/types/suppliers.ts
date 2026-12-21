import type { PayoutMethod as PayMethod } from '../lib/paymentMethods';
import type { Ref } from './products';

export type SupplierStatus = '' | 'active' | 'inactive';
export type BalanceFilter = '' | 'payable' | 'receivable' | 'balanced';
export type PurchasePayStatus = 'paid' | 'partial' | 'credit';
export type { PayMethod };

export interface SupplierRow {
  id: number;
  name: string;
  phone: string | null;
  phone_alt: string | null;
  email: string | null;
  address: string | null;
  notes: string | null;
  branch_id: number | null;
  branch: Ref | null;
  balance: number;
  opening_balance: number;
  is_active: boolean;
  payable: number;     // نحن مدينون له
  receivable: number;  // هو مدين لنا (دفعات مقدمة / مرتجعات)
  total_purchases: number;
  purchase_invoices_count?: number;
  created_at: string;
}

export interface SupplierProfile extends SupplierRow {
  stats: { invoices: number; total_purchases: number; total_paid: number; total_refunds: number; returns: number; devices: number; last_purchase: string | null };
}

export interface SupplierSummary {
  total: number; active: number; inactive: number;
  payable_count: number; receivable_count: number; balanced_count: number;
  total_payable: number; total_receivable: number;
}

export interface ImeiMatch { imei: string; product: string | null; status: string; invoice: { id: number; number: string; invoice_date: string } | null; supplier_id: number | null }

export interface SupplierPayload {
  name: string; phone?: string; phone_alt?: string; branch_id?: number | null; notes?: string; opening_balance?: number;
}

export interface SupplierStatementEntry {
  id: number; type: string; label: string; debit: number; credit: number; balance_after: number;
  notes: string | null; date: string; reference_number: string | null; kind: 'purchase' | 'voucher' | null; reference_id: number | null;
}
export interface SupplierStatement {
  opening_balance: number; total_debit: number; total_credit: number; closing_balance: number; entries: SupplierStatementEntry[];
}

export interface PurchaseRow {
  id: number;
  number: string;
  supplier_id: number;
  supplier?: Ref | null;
  branch: Ref | null;
  user: Ref | null;
  supplier_reference: string | null;
  invoice_date: string;
  due_date: string | null;
  subtotal: number; discount: number; total: number; paid_amount: number; due_amount: number;
  status: 'posted' | 'cancelled';
  payment_status: PurchasePayStatus;
  payment_method: PayMethod | null;
  has_attachment: boolean;
  attachment_name: string | null;
  items_count?: number;
  notes: string | null;
  created_at: string;
}

export interface PurchaseDetail extends PurchaseRow {
  items: {
    id: number; quantity: number; unit_cost: number; line_total: number;
    product: { id: number; name: string; barcode: string | null; tracks_imei: boolean } | null;
    imeis: { id: number; imei: string; imei2?: string | null; serial?: string | null; status: string }[];
  }[];
}

export interface SupplierProductRow { id: number; name: string; barcode: string | null; tracks_imei: boolean; quantity: number; total: number; last_date: string; invoices: number }
export interface SupplierDevice {
  id: number; imei: string; status: string; cost?: number;
  product: Ref | null; branch: Ref | null; purchase_invoice: { id: number; number: string; invoice_date: string } | null;
}

export interface VoucherPayload { direction: 'pay' | 'receive'; amount: number; method: PayMethod; reference?: string; notes?: string }
