export interface AuthUser {
  id: number;
  name: string;
  username: string;
  email: string | null;
  phone: string | null;
}

export interface AuthRole {
  id: number;
  slug: 'owner' | 'company_manager' | 'branch_manager' | 'cashier' | 'accountant';
  name: string;
  level: number;
  all_branches: boolean;
}

export interface AuthBranch {
  id: number;
  code: string;
  name: string;
}

/** Response of POST /auth/login and POST /setup */
export interface AuthSession {
  token: string;
  token_type: 'Bearer';
  user: AuthUser;
  role: AuthRole;
  branch: AuthBranch | null;
  all_branches: boolean;
  permissions: Record<string, boolean>;
  modules: Record<string, Record<string, boolean>>;
}

export interface LoginPayload {
  username: string; // username, email or phone
  password: string;
  app?: 'cashier' | 'manager';
  device_name?: string;
}
