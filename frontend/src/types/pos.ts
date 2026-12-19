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
}

export interface Customer {
  id: number;
  name: string;
  phone: string | null;
  balance: number;
  credit_limit: number | null;
}

export type OrderType = 'in_store' | 'pickup' | 'delivery';
export type PaymentMethod = 'cash' | 'knet';

export interface CartLine {
  product: Product;
  quantity: number;
  /** Serialized products: one IMEI per unit. */
  imeis: string[];
}

/** POST /sales */
export interface CheckoutPayload {
  customer_id?: number;
  order_type: OrderType;
  delivery_address?: string;
  discount?: number;
  items: { product_id: number; quantity?: number; imeis?: string[] }[];
  payments: { method: PaymentMethod; amount: number; reference?: string }[];
}

export interface CheckoutResult {
  invoice: {
    id: number;
    number: string;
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

/** A parked cart (Hold), kept on this device only. */
export interface HeldOrder {
  id: string;
  at: string;
  lines: CartLine[];
  customer: Customer | null;
  orderType: OrderType;
  deliveryAddress: string;
  discount: number;
}
