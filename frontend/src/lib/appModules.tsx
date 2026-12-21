import { tt } from '../i18n';
/** The system's modules: one source for the launcher tiles and the store page. */
export interface AppTile {
  to: string;
  label: string;
  permission: string;
  color: string;
  icon: React.ReactNode;
  /** One line for the store page (same source as the launcher tiles). */
  desc: string;
}

const PosIcon = (
  <svg viewBox="0 0 48 48" width="48" height="48" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="3" strokeLinejoin="round" strokeLinecap="round">
    <rect x="8" y="22" width="32" height="18" rx="3" />
    <path d="M14 22V10h20v12" />
    <path d="M19 15h10M15 29h4M22 29h4M29 29h4M15 34h18" />
  </svg>
);

const SalesIcon = (
  <svg viewBox="0 0 48 48" width="48" height="48" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="3" strokeLinejoin="round" strokeLinecap="round">
    <path d="M12 6h24v36l-4-3-4 3-4-3-4 3-4-3-4 3z" />
    <path d="M18 15h12M18 22h12M18 29h7" />
  </svg>
);

const CustomersIcon = (
  <svg viewBox="0 0 48 48" width="48" height="48" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="3" strokeLinejoin="round" strokeLinecap="round">
    <circle cx="19" cy="16" r="7" />
    <path d="M6 40c0-7.5 5.8-12 13-12s13 4.5 13 12" />
    <path d="M31 10.5a7 7 0 0 1 0 11M35 28.5c4.3 1.6 7 5.3 7 11.5" />
  </svg>
);

const ProductsIcon = (
  <svg viewBox="0 0 48 48" width="48" height="48" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="3" strokeLinejoin="round" strokeLinecap="round">
    <path d="M24 5 41 14v20L24 43 7 34V14z" />
    <path d="M7 14l17 9 17-9M24 23v20" />
  </svg>
);

const SuppliersIcon = (
  <svg viewBox="0 0 48 48" width="48" height="48" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="3" strokeLinejoin="round" strokeLinecap="round">
    <path d="M4 12h24v20H4zM28 19h8l7 7v6H28z" />
    <circle cx="12" cy="36" r="4" /><circle cx="35" cy="36" r="4" />
  </svg>
);

const PurchasesIcon = (
  <svg viewBox="0 0 48 48" width="48" height="48" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="3" strokeLinejoin="round" strokeLinecap="round">
    <path d="M5 8h6l5 22h22l4-15H14" />
    <circle cx="19" cy="38" r="3" /><circle cx="35" cy="38" r="3" />
    <path d="M27 14v10M22 19l5 5 5-5" />
  </svg>
);

const svg = (d: React.ReactNode) => (
  <svg viewBox="0 0 48 48" width="48" height="48" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="3" strokeLinejoin="round" strokeLinecap="round">{d}</svg>
);
const BranchesIcon = svg(<><path d="M6 20 24 8l18 12" /><path d="M10 18v22h28V18" /><path d="M20 40V28h8v12" /></>);
const UsersIcon = svg(<><circle cx="18" cy="16" r="6" /><path d="M6 38c0-6.6 5.4-11 12-11 3 0 5.8.9 7.9 2.5" /><path d="M36 26l7 3v6c0 4-3 6.5-7 8-4-1.5-7-4-7-8v-6z" /></>);
const ReportsIcon = svg(<><path d="M8 40V8" /><path d="M8 40h32" /><rect x="14" y="24" width="6" height="12" /><rect x="24" y="16" width="6" height="20" /><rect x="34" y="10" width="6" height="26" /></>);
const ReturnsIcon = svg(<><path d="M10 14 4 20l6 6" /><path d="M4 20h24a12 12 0 0 1 0 24h-6" /><path d="M30 6l8 4v8c0 5-3.5 8-8 10" /></>);
const ShiftsIcon = svg(<><rect x="6" y="18" width="36" height="22" rx="3" /><path d="M6 26h36" /><circle cx="24" cy="10" r="6" /><path d="M24 7v3l2 2" /><path d="M14 33h6" /></>);
const OrdersIcon = svg(<><rect x="14" y="4" width="20" height="40" rx="4" /><path d="M21 38h6" /><path d="M19 14h10M19 20h10M19 26h6" /></>);
const AuditIcon = svg(<><path d="M24 4 40 10v12c0 10-7 17-16 22C15 39 8 32 8 22V10z" /><path d="M17 23l5 5 9-10" /></>);
const SettingsIcon = svg(<><circle cx="24" cy="24" r="6" /><path d="M24 4v6M24 38v6M4 24h6M38 24h6M9.9 9.9l4.2 4.2M33.9 33.9l4.2 4.2M9.9 38.1l4.2-4.2M33.9 14.1l4.2-4.2" /></>);
/** device icon for قسم المستعمل (same idea as Icons.smartphone in the app) */
const UsedIcon = svg(<><rect x="13" y="4" width="22" height="40" rx="4" /><path d="M21 38h6" /><path d="M18 12l4 4 8-8" /></>);
/** checked list on a clipboard for الجرد (Icons.fact_check_outlined in the app) */
const StocktakeIcon = svg(<><path d="M17 9H10v33h28V9h-7" /><rect x="17" y="5" width="14" height="8" rx="2" /><path d="M16 22l2.5 2.5L23 20M27 22h6M16 33l2.5 2.5L23 31M27 33h6" /></>);
/** wrench for قسم الصيانة (Icons.build_outlined in the app) */
const RepairsIcon = svg(<><path d="M30 6a10 10 0 0 0-9.4 13.4L6 34l8 8 14.6-14.6A10 10 0 0 0 42 18l-6 6-6-2-2-6z" /></>);
const WarrantyIcon = svg(<><path d="M24 4 40 10v12c0 10-7 17-16 22C15 39 8 32 8 22V10z" /><path d="M24 14v10l6 4" /></>);
const LicenseIcon = svg(<><circle cx="16" cy="24" r="8" /><path d="M24 24h18v6M36 24v5" /><path d="M14 22h4" /></>);

/** Apps are added step by step; each tile shows only with its permission. */
export const APPS: AppTile[] = [
  { to: '/pos', label: tt("نقطة البيع"), permission: 'sales.create', color: '#e47911', icon: PosIcon, desc: tt("بيع سريع بالباركود و IMEI، كاش وكي نت ودفع جزئي، تعليق الطلبات وطباعة فاتورة حرارية أو A4.") },
  { to: '/sales', label: tt("المبيعات"), permission: 'sales.view', color: '#007185', icon: SalesIcon, desc: tt("كل الفواتير مع البحث والفلاتر، التعديل والإلغاء بصلاحية، وإرسال الفاتورة بالواتساب.") },
  { to: '/products', label: tt("المنتجات"), permission: 'products.view', color: '#067d62', icon: ProductsIcon, desc: tt("منتجات بأسعار لكل فرع، مخزون لحظي، أجهزة برقم IMEI وصور وتصنيفات.") },
  { to: '/used', label: tt("قسم المستعمل"), permission: 'used.view', color: '#8a3b00', icon: UsedIcon, desc: tt("شراء الأجهزة المستعملة من العملاء بالصور و IMEI، عرضها في نقطة البيع، وبيعها مع ضمان 7 أيام / شهر / شهرين.") },
  { to: '/stocktakes', label: tt("الجرد"), permission: 'stocktake.view', color: '#0b5563', icon: StocktakeIcon, desc: tt("عدّ المخزون بالماسح والكاميرا، كشف الناقص والزايد والأجهزة المفقودة، ثم اعتماد المدير وتصحيح الكميات.") },
  { to: '/repairs', label: tt("قسم الصيانة"), permission: 'repairs.view', color: '#6b4f00', icon: RepairsIcon, desc: tt("استلام الأجهزة بفحص وصور و IMEI، حجز قطع الغيار، عرض السعر بالواتساب، التالف، الفاتورة والضمان.") },
  { to: '/customers', label: tt("العملاء"), permission: 'customers.view', color: '#5a3e9b', icon: CustomersIcon, desc: tt("ملف العميل: فواتيره وأجهزته ومرتجعاته وكشف حساب وحد ائتمان وسندات قبض.") },
  { to: '/suppliers', label: tt("الموردين"), permission: 'suppliers.view', color: '#8c4b00', icon: SuppliersIcon, desc: tt("حسابات الموردين، الدفعات، كشف الحساب، والأجهزة المشتراة من كل مورد.") },
  { to: '/purchases', label: tt("المشتريات"), permission: 'purchases.view', color: '#b12704', icon: PurchasesIcon, desc: tt("فواتير شراء مع مرفقات، استلام الأجهزة برقم IMEI وتحديث التكلفة والمخزون.") },
  { to: '/branches', label: tt("الفروع"), permission: 'branches.view', color: '#146eb4', icon: BranchesIcon, desc: tt("فروع متعددة، تحويل مخزون بين الفروع مع استلام أو رفض.") },
  { to: '/users', label: tt("المستخدمون والصلاحيات"), permission: 'users.view', color: '#37475a', icon: UsersIcon, desc: tt("مستخدمون وأدوار وصلاحيات دقيقة لكل شاشة وكل إجراء.") },
  { to: '/reports', label: tt("التقارير المالية"), permission: 'reports.profit|reports.capital', color: '#1b7f3b', icon: ReportsIcon, desc: tt("الأرباح ورأس المال وطرق الدفع وحركة المخزون وتقرير الأجهزة.") },
  { to: '/returns', label: tt("المرتجعات والكفالة"), permission: 'returns.view', color: '#c45500', icon: ReturnsIcon, desc: tt("مرتجعات المبيعات والمشتريات، فحص الجهاز، وبطاقة كفالة برقم IMEI.") },
  { to: '/warranty', label: tt("استعلام الضمان"), permission: 'returns.view', color: '#1b6e3a', icon: WarrantyIcon, desc: tt("برقم هاتف العميل أو IMEI / السيريال: تاريخ الشراء، الفرع، الكاشير، مدة الضمان وحالته بدون الفاتورة الورقية.") },
  { to: '/shifts', label: tt("الورديات والصندوق"), permission: 'cash.open_close|cash.view_all', color: '#0f6e6e', icon: ShiftsIcon, desc: tt("فتح وإغلاق الوردية، الكاش المتوقع والمعدود، العجز والزيادة ومراجعة المدير.") },
  { to: '/app-orders', label: tt("طلبات التطبيق"), permission: 'orders.manage', color: '#7b3f00', icon: OrdersIcon, desc: tt("استقبال طلبات تطبيق المتجر وحجز الأجهزة ثم قبولها كفاتورة.") },
  { to: '/audit', label: tt("سجل الرقابة"), permission: 'audit.view', color: '#4a4f57', icon: AuditIcon, desc: tt("سجل رقابة لكل عملية: من غيّر ماذا ومتى.") },
  { to: '/settings', label: tt("الإعدادات"), permission: 'settings.manage', color: '#565959', icon: SettingsIcon, desc: tt("العملة والطباعة والواتساب، النسخ الاحتياطي والاسترجاع، وتحديث النظام من الداخل.") },
  { to: '/license-admin', label: tt("التراخيص"), permission: 'licenses.manage', color: '#232f3e', icon: LicenseIcon, desc: tt("إدارة تراخيص النظام وتجديدها وإيقافها.") },
];
