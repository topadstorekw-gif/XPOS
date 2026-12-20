import { request, requestBlob, requestEnvelope } from './client';
import type { Page } from '../types/sales';
import type {
  BranchPayload, BranchRow, CapitalBreakdown, ExpensePayload, ExpenseRow, ExpenseSummary, LicenseAudit, LicenseOverview, LicensePayload, LicenseRow,
  PaymentMethodsReport, PermissionDef, ProductSalesReport, ProfitReport, CashierOption, RoleRow, TransferDetail, TransferPayload, TransferRow, UserDetail, UserPayload, UserRow,
} from '../types/admin';

export const qs = (params: Record<string, string | number | undefined | null>) => {
  const s = new URLSearchParams(Object.entries(params).filter(([, v]) => v !== undefined && v !== null && v !== '').map(([k, v]) => [k, String(v)])).toString();
  return s ? '?' + s : '';
};
type Meta = Page<unknown>['meta'];
const page = async <T,>(path: string): Promise<Page<T>> => { const e = await requestEnvelope<T[]>(path); return { data: e.data, meta: e.meta as Meta }; };

export const branchesApi = {
  list: () => request<BranchRow[]>('/branches'),
  create: (b: BranchPayload) => request<BranchRow>('/branches', { method: 'POST', body: b }),
  update: (id: number, b: Partial<BranchPayload>) => request<BranchRow>(`/branches/${id}`, { method: 'PUT', body: b }),
  /** PATCH /branches/{id}/status — شغال / موقوف (no data removed) */
  setStatus: (id: number, is_active: boolean) => request<BranchRow>(`/branches/${id}/status`, { method: 'PATCH', body: { is_active } }),
  setMain: (id: number) => request<BranchRow>(`/branches/${id}/main`, { method: 'PATCH' }),
};

export const transfersApi = {
  list: (f: { branch_id?: number; direction?: string; status?: string }, p = 1) => page<TransferRow>('/transfers' + qs({ ...f, page: p, per_page: 15 })),
  show: (id: number) => request<TransferDetail>(`/transfers/${id}`),
  create: (b: TransferPayload) => request<TransferRow>('/transfers', { method: 'POST', body: b }),
  receive: (id: number) => request<TransferRow>(`/transfers/${id}/receive`, { method: 'POST' }),
  reject: (id: number, reason: string) => request<TransferRow>(`/transfers/${id}/reject`, { method: 'POST', body: { reason } }),
  imeis: (productId: number, branchId: number) =>
    request<{ id: number; imei: string }[]>(`/imeis` + qs({ product_id: productId, branch_id: branchId, status: 'in_stock', per_page: 200 })),
};

export const usersApi = {
  list: (f: { search?: string; role?: string; status?: string; branch_id?: string }, p = 1) => page<UserRow>('/users' + qs({ ...f, page: p, per_page: 25 })),
  show: (id: number) => request<UserDetail>(`/users/${id}`),
  create: (b: UserPayload) => request<UserRow>('/users', { method: 'POST', body: b }),
  update: (id: number, b: Partial<UserPayload>) => request<UserRow>(`/users/${id}`, { method: 'PUT', body: b }),
  setStatus: (id: number, is_active: boolean) => request<{ id: number; is_active: boolean }>(`/users/${id}/status`, { method: 'PATCH', body: { is_active } }),
  resetPassword: (id: number, password: string) => request<null>(`/users/${id}/reset-password`, { method: 'POST', body: { password } }),
  revokeSessions: (id: number) => request<{ revoked: number }>(`/users/${id}/revoke-sessions`, { method: 'POST' }),
  /** PUT /users/{id}/permissions — overrides (null = back to role default) */
  setOverrides: (id: number, overrides: Record<string, boolean | null>) =>
    request<{ permissions: Record<string, boolean> }>(`/users/${id}/permissions`, { method: 'PUT', body: { overrides } }),
  roles: () => request<RoleRow[]>('/roles'),
  permissions: () => request<Record<string, PermissionDef[]>>('/permissions'),
  /** PUT /roles/{id}/permissions — owner only */
  setRolePermissions: (id: number, permissions: string[]) => request<unknown>(`/roles/${id}/permissions`, { method: 'PUT', body: { permissions } }),
};

export const reportsApi = {
  capital: (branchId: string, search: string) => request<CapitalBreakdown>('/reports/capital/breakdown' + qs({ branch_id: branchId, search })),
  /** userId: one cashier ('' = all) */
  profit: (from: string, to: string, branchId: string, userId = '') => request<ProfitReport>('/reports/profit' + qs({ from, to, branch_id: branchId, user_id: userId })),
  productSales: (from: string, to: string, branchId: string, userId = '') => request<ProductSalesReport>('/reports/profit/products' + qs({ from, to, branch_id: branchId, user_id: userId })),
  cashiers: (branchId: string) => request<CashierOption[]>('/reports/cashiers' + qs({ branch_id: branchId })),
  paymentMethods: (from: string, to: string, branchId: string, userId = '') => request<PaymentMethodsReport>('/reports/payment-methods' + qs({ from, to, branch_id: branchId, user_id: userId })),
  expenses: async (from: string, to: string, branchId: string, p = 1, userId = '') => {
    const e = await requestEnvelope<ExpenseRow[]>('/expenses' + qs({ from, to, branch_id: branchId, user_id: userId, page: p, per_page: 50 }));
    return { data: e.data, meta: e.meta as Meta, summary: (e as unknown as { summary: ExpenseSummary }).summary };
  },
  /** JSON, or multipart when a receipt file comes from the device */
  addExpense: (b: ExpensePayload, file?: File | null) => {
    if (!file) return request<ExpenseRow>('/expenses', { method: 'POST', body: b });
    const f = new FormData();
    Object.entries(b).forEach(([k, v]) => { if (v !== undefined && v !== null && v !== '') f.append(k, String(v)); });
    f.append('attachment', file);
    return request<ExpenseRow>('/expenses', { method: 'POST', body: f });
  },
  expenseAttachment: (id: number) => requestBlob(`/expenses/${id}/attachment`),
  deleteExpense: (id: number) => request<null>(`/expenses/${id}`, { method: 'DELETE' }),
};

export const licenseAdminApi = {
  overview: () => request<LicenseOverview>('/license-admin/overview'),
  list: (search: string, status: string, p = 1) => page<LicenseRow>('/license-admin/licenses' + qs({ search, status, page: p, per_page: 20 })),
  create: (b: LicensePayload) => request<LicenseRow>('/license-admin/licenses', { method: 'POST', body: b }),
  update: (id: number, b: Partial<LicensePayload>) => request<LicenseRow>(`/license-admin/licenses/${id}`, { method: 'PUT', body: b }),
  /** Kill-switch: stop / restore — never touches customer data */
  setStatus: (id: number, active: boolean, reason?: string) => request<LicenseRow>(`/license-admin/licenses/${id}/status`, { method: 'PATCH', body: { active, reason } }),
  renew: (id: number, expires_at: string | null) => request<LicenseRow>(`/license-admin/licenses/${id}/renew`, { method: 'POST', body: { expires_at } }),
  regenerate: (id: number) => request<LicenseRow>(`/license-admin/licenses/${id}/regenerate`, { method: 'POST' }),
  audit: (licenseId?: number, p = 1) => page<LicenseAudit>('/license-admin/audit' + qs({ license_id: licenseId, page: p, per_page: 30 })),
};
