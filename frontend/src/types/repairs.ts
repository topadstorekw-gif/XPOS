/** قسم الصيانة — GET /repairs, /repairs/{id} */
export type RepairStatus = 'received' | 'awaiting_approval' | 'in_repair' | 'ready' | 'delivered' | 'cancelled';
export type DeviceType = 'phone' | 'tablet' | 'laptop' | 'watch' | 'other';
export type CheckValue = 'ok' | 'fault' | 'na';
export type CheckKey = 'screen' | 'touch' | 'network' | 'battery' | 'fingerprint' | 'camera' | 'speaker' | 'charging';
export type PartStatus = 'reserved' | 'consumed' | 'released' | 'scrapped';
export type ScrapStatus = 'pending' | 'approved' | 'rejected';

export interface RepairTotals {
  parts_total: number; labor: number; discount: number; total: number; deposit: number; remaining: number;
  /** with products.view_cost only */
  parts_cost?: number; scrap_cost?: number; profit?: number;
}

export interface RepairWarranty { days: number; start: string | null; until: string; active: boolean; days_left: number; terms: string | null }

export interface RepairRow {
  id: number; number: string; status: RepairStatus; status_label: string;
  branch: { id: number; code: string; name: string } | null;
  customer_id: number | null; customer_name: string; customer_phone: string | null;
  device_type: DeviceType; device_model: string; imei: string | null; imei2: string | null; serial: string | null; issue: string;
  technician: { id: number; name: string } | null; user: string | null; promised_at: string | null; created_at: string; updated_at: string;
  customer_decision: 'approved' | 'rejected' | null; customer_decided_at: string | null; quote_sent_at: string | null;
  approved_at: string | null; approved_via: 'link' | 'staff' | null;
  invoice: { id: number; number: string } | null; delivered_at: string | null; cancelled_at: string | null; cancel_reason: string | null;
  warranty: RepairWarranty | null; photo_urls: string[]; totals: RepairTotals; parts_count: number; scraps_pending: number;
  next: RepairStatus[];
}

export interface RepairPart {
  id: number; status: PartStatus; quantity: number; unit_price: number; unit_cost: number | null; total: number;
  product: { id: number; name: string; sku: string | null; image_url: string | null };
  technician: string | null; created_at: string; consumed_at: string | null; released_at: string | null;
}

export interface RepairScrapLine {
  id: number; status: ScrapStatus; quantity: number; reason: string; unit_cost: number | null; product: string | null;
  technician: string | null; user: string | null; decider: string | null; decided_at: string | null; created_at: string;
}

export interface RepairActivity { action: string; user: string | null; at: string; properties: Record<string, unknown> | null }

export interface RepairTicket extends RepairRow {
  passcode: string | null; checklist: Partial<Record<CheckKey, CheckValue>>; accessories: string | null; diagnosis: string | null; notes: string | null;
  customer: { id: number; name: string; phone: string | null; balance: number } | null;
  delivered_by: string | null; cancelled_by: string | null;
  invoice_full: { id: number; number: string; total: number; paid_amount: number; due_amount: number; created_at: string } | null;
  public_url: string; parts: RepairPart[]; scraps: RepairScrapLine[]; activity: RepairActivity[];
  change_due?: number;
}

export interface RepairCounts extends Record<RepairStatus, number> { open: number; all: number; scraps_pending: number }

export interface RepairMeta {
  statuses: { key: RepairStatus; label: string; next: RepairStatus[] }[];
  device_types: DeviceType[];
  checks: CheckKey[];
  technicians: { id: number; name: string; role: string | null }[];
}

export interface RepairQuote { url: string; message: string; whatsapp_url: string; phone: string | null }

export interface ScrapRow {
  id: number; status: ScrapStatus; quantity: number; reason: string; created_at: string; unit_cost: number | null; total_cost: number | null;
  product: { id: number; name: string | null }; ticket: { id: number; number: string; device_model: string; customer_name: string } | null;
  technician: { id: number; name: string } | null; user: string | null; decider: string | null; decided_at: string | null; decision_notes: string | null; branch: string | null;
}

/** GET /reports/repairs */
export interface RepairReport {
  from: string; to: string;
  tickets: { tickets: number; revenue: number; labor: number; parts_sales: number; discounts: number; cost: number; profit: number; avg_ticket: number };
  by_technician: { technician_id: number | null; name: string | null; tickets: number; revenue: number; labor: number; parts_sales: number; discounts: number; cost: number; profit: number }[];
  parts_sales: { quantity: number; sales: number; cost: number; profit: number };
  top_parts: { product_id: number; name: string; quantity: number; sales: number; profit: number }[];
  scraps: { count: number; quantity: number; cost: number; by_technician: { name: string | null; count: number; cost: number }[] };
  open: Record<'received' | 'awaiting_approval' | 'in_repair' | 'ready', number>;
  cancelled: number;
}
