export type StockLevel = 'in' | 'low' | 'out';
export type WarrantyUnit = 'days' | 'months';
export type WarrantyType = 'local' | 'agent' | 'store';

export interface Ref { id: number; name: string }

/** GET /products item (catalog view) */
export interface CatalogProduct {
  id: number;
  /** shown name (English when the UI is English and name_en is set) */
  name: string;
  /** the stored Arabic name / description (edit forms) */
  name_ar?: string;
  name_en?: string | null;
  description_ar?: string | null;
  description_en?: string | null;
  sku: string | null;
  barcode: string | null;
  image_url: string | null;
  category_id: number | null;
  brand_id: number | null;
  category: Ref | null;
  brand: Ref | null;
  cost_price?: number; // only with products.view_cost
  cost_total?: number; // quantity × cost_price (products.view_cost)
  sale_price: number;
  price: number;
  min_sale_price: number | null;
  quantity: number;
  alert_quantity: number;
  tracks_imei: boolean;
  condition?: 'new' | 'used';
  warranty_period: number | null;
  warranty_unit: WarrantyUnit | null;
  warranty_type: WarrantyType | null;
  is_active: boolean;
  description: string | null;
  /** قطع الغيار */
  is_spare_part?: boolean;
  compatible_models?: string | null;
  part_grade?: PartGrade | null;
  technician_price?: number | null;
  sellable_in_pos?: boolean;
  usable_in_repair?: boolean;
  /** held for repair tickets / app orders; available = quantity − reserved */
  reserved?: number;
  available?: number;
  /** GET /products/{id} only: quantity in every branch */
  stocks?: { branch_id: number; quantity: number; branch?: { id: number; name: string } | null }[];
}

/** GET /imeis item */
export interface DeviceRow { id: number; imei: string; imei2: string | null; serial: string | null; product?: { id: number; name: string } | null; branch?: { id: number; name: string } | null }

export type PartGrade = 'original' | 'refurbished' | 'aftermarket';

export interface ProductSummary { all: number; active: number; inactive: number; in: number; low: number; out: number; shown: number; total_quantity: number; total_cost: number | null }

export interface ProductFilters {
  search: string;
  category_id: string;
  brand_id: string;
  stock: '' | StockLevel;
  status: '' | 'active' | 'inactive';
  /** '1' = spare parts only, '0' = without spare parts */
  spare_part?: '' | '0' | '1';
}

/** GET /imeis/{imei}/history */
export interface ImeiTrace {
  imei: { id: number; imei: string; imei2: string | null; serial: string | null; status: string; product: { id: number; name: string; barcode: string | null } | null; branch: { name: string } | null };
  summary: {
    status: string;
    came_from: { purchase: { id: number; number: string; invoice_date: string } | null; supplier: string | null; branch: string | null; date: string | null };
    went_to: { sale: { id: number; number: string } | null; customer: { id: number; name: string; phone: string | null } | null; branch: string | null; cashier: string | null; date: string | null } | null;
    last_return: { event: string; date: string; notes: string | null; reference: string | null; customer: { id: number; name: string } | null } | null;
    warranty: { period: number; unit: WarrantyUnit; type: WarrantyType; until: string | null; active: boolean } | null;
    current_branch: { name: string } | null;
    transfers: { event: string; from: string | null; to: string | null; at: string }[];
  };
  history: {
    id: number;
    event: string;
    created_at: string;
    notes: string | null;
    branch: { name: string } | null;
    from_branch: { name: string } | null;
    to_branch: { name: string } | null;
    customer: { name: string } | null;
    user: { name: string } | null;
    reference: { number?: string } | null;
  }[];
}
