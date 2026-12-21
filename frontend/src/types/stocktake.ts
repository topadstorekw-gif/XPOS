/** الجرد — /stocktakes */
export type StocktakeStatus = 'counting' | 'submitted' | 'approved' | 'cancelled';
export type StocktakeScope = 'all' | 'category' | 'used' | 'parts';

interface Person { id: number; name: string }

export interface StocktakeProgress {
  items: number;
  counted_items: number;
  devices_scanned: number;
  unexpected: number;
}

/** Approvers only (stocktake.approve); costs only with products.view_cost. Live until the approval stores them. */
export interface StocktakeTotals {
  missing_qty: number;
  extra_qty: number;
  uncounted: number;
  reserved_missing: number;
  moved: number;
  missing_cost?: number;
  extra_cost?: number;
  net_cost?: number;
}

/** GET /stocktakes item and GET /stocktakes/{id} */
export interface Stocktake {
  id: number;
  number: string;
  status: StocktakeStatus;
  scope: StocktakeScope;
  category: Person | null;
  branch: { id: number; code: string; name: string };
  user: Person | null;
  notes: string | null;
  created_at: string;
  submitted_at: string | null;
  submitted_by: Person | null;
  approved_at: string | null;
  approved_by: Person | null;
  approval_notes: string | null;
  cancelled_at: string | null;
  cancel_reason: string | null;
  /** true = this user counts without the system's figures (the server leaves them out of every answer) */
  blind: boolean;
  progress: StocktakeProgress;
  /** the server's clock when it answered: the time of each step is written with it (counted_at) */
  server_time: string;
  /** approvers only, like the totals */
  uncounted_as_zero?: boolean;
  totals?: StocktakeTotals;
}

/** GET /stocktakes/{id}/items */
export interface StocktakeItem {
  id: number;
  product: { id: number; name: string; name_en: string | null; barcode: string | null; sku: string | null; image: string | null; tracks_imei: boolean };
  tracks_imei: boolean;
  /** null = not counted yet; 0 = counted, none found */
  counted_qty: number | null;
  scanned_devices: number;
  counted_by: Person | null;
  counted_at: string | null;
  // approvers only
  expected_qty?: number;
  /** branch quantity at the moment of the count */
  system_qty?: number | null;
  difference?: number | null;
  /** its stock moved while it was being counted: count it again */
  moved?: boolean;
  unit_cost?: number;
  value?: number | null;
}

export type StocktakeReason = 'unknown' | 'sold' | 'other_branch' | 'reserved' | 'status';

/** GET /stocktakes/{id}/devices (id = the stocktake row, not the IMEI) */
export interface StocktakeDevice {
  id: number;
  code: string;
  imei: string | null;
  imei2: string | null;
  serial: string | null;
  product: { id: number; name: string } | null;
  state: 'found' | 'missing' | 'unexpected';
  reason?: StocktakeReason | null;
  reason_label?: string | null;
  scanned_at: string | null;
  scanned_by: Person | null;
  cost?: number;
}

/** POST /stocktakes/{id}/scan */
export interface StocktakeScan {
  kind: 'device' | 'product' | 'already' | 'unexpected';
  message: string | null;
  item?: StocktakeItem | null;
  device?: StocktakeDevice | null;
  progress: StocktakeProgress;
}

/** Answer of a total by hand (PUT items) and of a scan taken back (DELETE devices) */
export interface StocktakeStep { item: StocktakeItem | null; progress: StocktakeProgress }

export interface StocktakeStart {
  branch_id?: number;
  scope: StocktakeScope;
  category_id?: number;
  notes?: string;
}

export type StocktakeItemFilter = 'all' | 'counted' | 'uncounted' | 'diff';
export type StocktakeDeviceFilter = 'found' | 'missing' | 'unexpected';
