import type { AuthSession } from './auth';

/** GET /setup/status */
export interface SetupStatus {
  setup_required: boolean;
  license: {
    valid: boolean;
    code: string;
    message: string;
    requires_key: boolean;
  };
  defaults: { timezone: string; currency: string };
  currencies: { code: string; decimals: number }[];
}

/** POST /setup */
export interface SetupPayload {
  company_name: string;
  phone: string;
  email: string;
  address?: string;
  owner_name: string;
  timezone: string;
  currency: string;
  password: string;
  password_confirmation: string;
  license_key?: string;
}

export type SetupField = keyof SetupPayload;

export interface SetupResponse extends AuthSession {
  company: {
    name: string;
    phone: string;
    email: string;
    address: string | null;
    timezone: string;
    currency: string;
  };
}
