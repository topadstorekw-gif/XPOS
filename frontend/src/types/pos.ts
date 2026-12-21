import type { PaymentMethod } from '../lib/paymentMethods';

/** GET /products (branch-scoped: price + quantity are for the current branch). */
export interface Product {
  id: number;
  name: string;
  sku: string | null;
  barcode: string | null;
  price: number;
  quantity: number;
  tracks_imei: boolean;
  is_active: boolean;
  image_url: string | null;
  category: { id: number; name: string } | null;
  /** used = قسم المستعمل (one device per product) */
  condition?: 'new' | 'used';
  /** قطع الغيار: technician / wholesale price tier, compatible models, grade; available excludes repair reservations */
  is_spare_part?: boolean;
  technician_price?: number | null;
  compatible_models?: string | null;
  part_grade?: 'original' | 'refurbished' | 'aftermarket' | null;
  available?: number;
  reserved?: number;
}

/** POS grid section: everything, قسم المستعمل (condition = used) or قطع الغيار (spare_part = 1) — each one is fetched from the server. */
export type PosSection = 'all' | 'used' | 'parts';

export interface Customer {
  id: number;
  name: string;
  phone: string | null;
  balance: number;
  credit_limit: number | null;
}

export type OrderType = 'in_store' | 'pickup' | 'delivery';
export type { PaymentMethod };

export interface CartLine {
  product: Product;
  quantity: number;
  /** Serialized products: one IMEI per unit. */
  imeis: string[];
  /** Manual unit price (needs the manager approval on the server) — undefined = list price. */
  price?: number;
  /** Warranty chosen at sale for a used device: 0 = none, 7 / 30 / 60 / custom days. */
  warrantyDays?: number;
  /** Spare part sold with a warranty: its terms (printed on the invoice). */
  warrantyTerms?: string;
}

/** POST /sales */
export interface CheckoutPayload {
  customer_id?: number;
  send_whatsapp?: boolean;
  source?: 'pos' | 'app';
  order_type: OrderType;
  delivery_address?: string;
  discount?: number;
  items: { product_id: number; quantity?: number; imeis?: string[]; unit_price?: number; warranty_days?: number; warranty_terms?: string }[];
  payments: { method: PaymentMethod; amount: number; reference?: string }[];
  /** one-time manager approval (manual price / below cost) */
  override_token?: string;
}

/** 403 manager_override_required → context.lines */
export interface OverrideLine { product_id: number; product: string; imei: string | null; list_price: number; price: number; net: number; cost?: number; manual: boolean; below_cost: boolean }

/** GET /products/lookup/{code} */
export type LookupResult =
  | { type: 'product'; product: Product }
  | { type: 'imei'; product: Product; imei: { id: number; imei: string; imei2: string | null; serial: string | null } }
  | { type: 'imei_matches'; matches: { id: number; imei: string; imei2: string | null; serial: string | null; product: { id: number; name: string } | null }[] };

export interface CheckoutResult {
  invoice: {
    id: number;
    number: string;
    created_at: string;
    discount: number;
    subtotal: number;
    delivery_address: string | null;
    customer: { id: number; name: string; phone: string | null } | null;
    items: { id: number; quantity: number; line_total: number; product: { id: number; name: string } }[];
    total: number;
    paid_amount: number;
    due_amount: number;
    payment_status: 'paid' | 'partial' | 'unpaid';
    order_type: OrderType;
  };
  change_due: number;
  public_url: string;
}

/** GET /cash-sessions/current */
export interface CashSessionSummary {
  session: { id: number; opening_cash: number; opened_at: string };
  expected_cash: number;
}

export type InvoiceFormat = '80mm' | 'a4';

/** A parked cart (Hold) as the POS shows it. Server holds have `serverId`; offline ones wait in the local queue. */
export interface HeldOrder {
  id: string; // uuid (same on server and device → idempotent sync)
  serverId?: number;
  pending?: boolean; // saved locally, not yet synced
  syncError?: string; // the server refused it: kept on the device, never dropped
  at: string;
  user?: string;
  lines: CartLine[];
  customer: Customer | null;
  orderType: OrderType;
  deliveryAddress: string;
  discount: number;
  total: number;
}

/** GET /held-orders item */
export interface HeldOrderDto {
  id: number;
  uuid: string;
  cash_session_id: number | null;
  order_type: OrderType;
  delivery_address: string | null;
  discount: number;
  total: number;
  held_at: string;
  user: { id: number; name: string } | null;
  customer: Customer | null;
  items: { product_id: number; quantity: number; imeis: string[]; unavailable_imeis?: string[]; product: Product | null }[];
}

/** POST /held-orders */
export interface HoldPayload {
  uuid: string;
  customer_id?: number;
  order_type: OrderType;
  delivery_address?: string;
  discount?: number;
  held_at: string;
  items: { product_id: number; quantity?: number; imeis?: string[] }[];
}
