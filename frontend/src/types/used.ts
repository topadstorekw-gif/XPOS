import type { PayoutMethod } from '../lib/paymentMethods';

/** قسم المستعمل — GET /used-devices */
export type UsedState = 'available' | 'sold' | 'returned';

export interface UsedDevice {
  id: number;
  number: string;
  created_at: string;
  state: UsedState;
  name: string;
  product_id: number;
  image_url: string | null;
  photos: string[];
  imei: { id: number; imei: string; imei2: string | null; serial: string | null; status: string } | null;
  ram: string | null;
  source: string | null;
  inspection_notes: string | null;
  seller: { name: string; phone: string | null; customer_id: number | null };
  /** null without products.view_cost */
  cost: number | null;
  sale_price: number;
  payment_method: PayoutMethod;
  user: string | null;
  branch: string | null;
  sale: {
    invoice: { id: number; number: string };
    date: string;
    price: number;
    customer: { id: number; name: string; phone: string | null } | null;
    cashier: string | null;
    warranty: { period: number; unit: string; until: string } | null;
    profit: number | null;
  } | null;
}

export interface UsedCounts { all: number; available: number; sold: number; returned: number; capital: number | null }
