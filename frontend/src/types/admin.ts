import type { Ref } from './products';

export interface BranchRow {
  id: number; code: string; name: string; phone: string | null; address: string | null;
  is_active: boolean; is_main: boolean; users_count: number; stock_units: number;
  pending_in: number; pending_out: number; open_shifts: number;
}
export interface BranchPayload { code: string; name: string; phone?: string | null; address?: string | null }

export type TransferStatus = 'pending' | 'received' | 'rejected';
export interface TransferRow {
  id: number; number: string; status: TransferStatus; notes: string | null; created_at: string; processed_at?: string | null;
  from_branch: { id: number; code: string; name: string }; to_branch: { id: number; code: string; name: string };
  creator: Ref | null; processor: Ref | null; items_count: number; reject_reason?: string | null;
}
export interface TransferDetail extends TransferRow {
  items: { id: number; quantity: number; product: { id: number; name: string; barcode: string | null } | null; imeis: { id: number; imei: string; status: string }[] }[];
}
export interface TransferPayload { from_branch_id: number; to_branch_id: number; notes?: string; items: { product_id: number; quantity?: number; imeis?: string[] }[] }

export interface RoleRow { id: number; slug: string; name: string; level: number; all_branches: boolean; permissions: string[] }
export interface PermissionDef { key: string; group: string; name: string; is_sensitive: boolean }
export interface UserRow {
  id: number; name: string; username: string; email: string | null; phone: string | null; is_active: boolean;
  role: { id: number; slug: string; name: string; level: number }; role_id: number;
  branch: { id: number; code: string; name: string } | null; branch_id: number | null; branches: Ref[];
  last_login_at: string | null; active_sessions: number; created_at: string;
}
export interface UserDetail extends UserRow { permissions: Record<string, boolean>; overrides: Record<string, boolean> }
export interface UserPayload {
  name: string; username: string; email?: string | null; phone?: string | null; password?: string;
  role_id: number; branch_id: number | null; branch_ids: number[]; is_active?: boolean;
}

export interface CapitalRow { id: number | null; name: string; products?: number; quantity: number; total: number }
export interface CapitalProduct { id: number; name: string; barcode: string | null; tracks_imei: boolean; category: string | null; brand: string | null; quantity: number; unit_cost: number; total: number }
export interface CapitalBreakdown { total: number; quantity: number; products: CapitalProduct[]; by_category: CapitalRow[]; by_brand: CapitalRow[] }
export interface ProfitTotals { invoices: number; gross_sales: number; discounts: number; net_sales: number; cogs: number; gross_profit: number; margin_percent: number; expenses: number; net_profit: number }
export interface ProfitReport { from: string; to: string; cashier: Ref | null; totals: ProfitTotals; branches: ({ branch: { id: number; name: string } | null } & Omit<ProfitTotals, 'expenses' | 'net_profit'>)[] }
/** GET /reports/profit/products — products sold (by one cashier or all) */
export interface ProductSalesReport {
  from: string; to: string;
  products: { product: { id: number; name: string; barcode: string | null; condition?: 'new' | 'used' }; quantity: number; returned_quantity: number; sales: number; cost: number; profit: number }[];
  totals: { quantity: number; sales: number; cost: number; profit: number };
  /** قسم المستعمل: the same totals for used devices only */
  used?: { count: number; quantity: number; sales: number; cost: number; profit: number };
}
/** GET /reports/cashiers — cashier filter options of a branch */
export interface CashierOption { id: number; name: string; role: string | null; branch: string | null; is_active: boolean }
export interface PaymentMethodsReport {
  sales_payments: Record<string, number>; collections: Record<string, number>;
  total_cash: number; total_knet: number; deferred_sales: number; deferred_still_due: number; total_collected: number;
  /** every customer method in display order (absent on an older server) */
  methods?: { method: string; label: string; sales: number; collections: number; repair_deposits: number; total: number }[];
}
export interface ExpenseRow {
  id: number; title: string; category: string; amount: number; expense_date: string; method: string; notes: string | null;
  branch: Ref | null; user: Ref | null; created_at: string; has_attachment?: boolean;
}
export interface ExpenseSummary { total: number; by_category: { category: string; label: string; total: number; count: number }[]; categories: Record<string, string> }
export interface ExpensePayload { title: string; category: string; amount: number; expense_date: string; method: string; branch_id?: number; notes?: string; attachment_media_id?: number }

export type LicenseStatus = 'active' | 'expired' | 'suspended';
export interface LicenseRow {
  id: number; key: string; customer_name: string; contact: string | null; plan: 'subscription' | 'lifetime';
  max_branches: number | null; max_users: number | null; starts_at: string; expires_at: string | null;
  status: 'active' | 'suspended'; effective_status: LicenseStatus; domain: string | null; suspend_reason: string | null; notes: string | null;
  last_check_at: string | null; last_domain: string | null; last_version: string | null; created_at: string;
}
export interface LicensePayload {
  customer_name: string; contact?: string | null; plan: 'subscription' | 'lifetime'; max_branches?: number | null; max_users?: number | null;
  starts_at: string; expires_at?: string | null; domain?: string | null; notes?: string | null;
}
export interface LicenseOverview {
  installation: { valid: boolean; code: string; message: string; key_masked: string | null; payload: Record<string, unknown> | null };
  server_mode: boolean;
  counts: { total: number; active: number; expired: number; suspended: number };
}
export interface LicenseAudit {
  id: number; action: string; created_at: string; ip: string | null; notes: string | null;
  before: Record<string, unknown> | null; after: Record<string, unknown> | null;
  user: Ref | null; license: { id: number; customer_name: string } | null;
}
