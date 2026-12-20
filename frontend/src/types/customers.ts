import type { PaymentMethod } from './pos';
import type { PaymentStatus, SaleSource } from './sales';

export type CustomerTab = 'all' | 'with_debt' | 'settled' | 'overdue' | 'with_imei';

export interface CustomerRecord {
  id: number;
  name: string;
  phone: string | null;
  phone_alt: string | null;
  email: string | null;
  civil_id: string | null;
  address: string | null;
  balance: number;
  credit_limit: number | null;
  branch_id: number | null;
  branch: { id: number; code: string; name: string } | null;
  notes: string | null;
  created_at: string;
}

/** GET /customers item */
export interface CustomerRow extends CustomerRecord {
  last_purchase_at: string | null;
  invoices_count: number;
}

/** GET /customers/summary */
export interface CustomerSummary {
  total: number;
  with_debt: number;
  settled: number;
  with_imei: number;
  overdue: number;
  total_due: number;
  overdue_days: number;
}

/** GET /customers/{id} */
export interface CustomerProfile {
  customer: CustomerRecord;
  stats: {
    invoices: number;
    total_purchases: number;
    total_paid: number;
    open_invoices: number;
    returns: number;
    total_returns: number;
    receipts_total: number;
    devices: number;
    last_purchase_at: string | null;
    overdue: boolean;
    balance: number;
  };
}

/** GET /customers/{id}/invoices item */
export interface CustomerInvoice {
  id: number;
  number: string;
  created_at: string;
  status: 'completed' | 'voided';
  payment_status: PaymentStatus;
  source: SaleSource;
  total: number;
  paid_amount: number;
  due_amount: number;
  user_id: number;
  user: { id: number; name: string } | null;
  branch: { id: number; code: string; name: string } | null;
}

export interface CustomerProduct { product_id: number; name: string; quantity: number; total: number; invoices: number; last_bought_at: string }

export interface CustomerDevice {
  id: number;
  product: string | null;
  imei: string | null;
  imei2: string | null;
  serial: string | null;
  invoice: { id: number; number: string; branch: string | null };
  unit_price: number;
  sold_at: string;
  returned_at: string | null;
  status: 'sold' | 'returned' | string;
}

export interface CustomerReturn {
  id: number;
  number: string;
  return_number: string;
  branch: string | null;
  sold_at: string;
  returned_at: string | null;
  reason: string | null;
  by: string | null;
  total: number;
  refunded: number;
  debt_cleared: number;
  items: { product: string | null; quantity: number; imei: string | null; serial?: string | null; line_total: number }[];
}

export interface LedgerEntry {
  id: number;
  type: string;
  debit: number;
  credit: number;
  balance_after: number;
  notes: string | null;
  created_at: string;
  reference: { id: number; number?: string } | null;
}

export interface Statement {
  opening_balance: number;
  total_debit: number;
  total_credit: number;
  closing_balance: number;
  entries: LedgerEntry[];
}

export interface CustomerPayload {
  name: string;
  phone: string | null;
  phone_alt: string | null;
  email: string | null;
  address: string | null;
  branch_id?: number | null;
  credit_limit: number | null;
  notes: string | null;
}

export interface ReceiptPayload { amount: number; method: PaymentMethod; reference?: string; notes?: string }
