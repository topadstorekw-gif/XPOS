import { tt } from '../i18n';
import { ICON_GROUP, type AppIconId, type IconGroup } from './appIcons';

/** The system's modules: one source for the launcher tiles and the store page. */
export interface AppTile {
  to: string;
  label: string;
  permission: string;
  icon: AppIconId;
  /** One line for the store page (same source as the launcher tiles). */
  desc: string;
}

/** Apps are added step by step; each tile shows only with its permission. */
export const APPS: AppTile[] = [
  { to: '/pos', label: tt("نقطة البيع"), permission: 'sales.create', icon: 'pos', desc: tt("بيع سريع بالباركود و IMEI، كاش وكي نت ودفع جزئي، تعليق الطلبات وطباعة فاتورة حرارية أو A4.") },
  { to: '/sales', label: tt("المبيعات"), permission: 'sales.view', icon: 'sales', desc: tt("كل الفواتير مع البحث والفلاتر، التعديل والإلغاء بصلاحية، وإرسال الفاتورة بالواتساب.") },
  { to: '/products', label: tt("المنتجات"), permission: 'products.view', icon: 'products', desc: tt("منتجات بأسعار لكل فرع، مخزون لحظي، أجهزة برقم IMEI وصور وتصنيفات.") },
  { to: '/used', label: tt("قسم المستعمل"), permission: 'used.view', icon: 'used', desc: tt("شراء الأجهزة المستعملة من العملاء بالصور و IMEI، عرضها في نقطة البيع، وبيعها مع ضمان 7 أيام / شهر / شهرين.") },
  { to: '/stocktakes', label: tt("الجرد"), permission: 'stocktake.view', icon: 'stocktake', desc: tt("عدّ المخزون بالماسح والكاميرا، كشف الناقص والزايد والأجهزة المفقودة، ثم اعتماد المدير وتصحيح الكميات.") },
  { to: '/repairs', label: tt("قسم الصيانة"), permission: 'repairs.view', icon: 'repairs', desc: tt("استلام الأجهزة بفحص وصور و IMEI، حجز قطع الغيار، عرض السعر بالواتساب، التالف، الفاتورة والضمان.") },
  { to: '/customers', label: tt("العملاء"), permission: 'customers.view', icon: 'customers', desc: tt("ملف العميل: فواتيره وأجهزته ومرتجعاته وكشف حساب وحد ائتمان وسندات قبض.") },
  { to: '/suppliers', label: tt("الموردين"), permission: 'suppliers.view', icon: 'suppliers', desc: tt("حسابات الموردين، الدفعات، كشف الحساب، والأجهزة المشتراة من كل مورد.") },
  { to: '/purchases', label: tt("المشتريات"), permission: 'purchases.view', icon: 'purchases', desc: tt("فواتير شراء مع مرفقات، استلام الأجهزة برقم IMEI وتحديث التكلفة والمخزون.") },
  { to: '/branches', label: tt("الفروع"), permission: 'branches.view', icon: 'branches', desc: tt("فروع متعددة، تحويل مخزون بين الفروع مع استلام أو رفض.") },
  { to: '/users', label: tt("المستخدمون والصلاحيات"), permission: 'users.view', icon: 'users', desc: tt("مستخدمون وأدوار وصلاحيات دقيقة لكل شاشة وكل إجراء.") },
  { to: '/reports', label: tt("التقارير المالية"), permission: 'reports.profit|reports.capital', icon: 'reports', desc: tt("الأرباح ورأس المال وطرق الدفع وحركة المخزون وتقرير الأجهزة.") },
  { to: '/returns', label: tt("المرتجعات والكفالة"), permission: 'returns.view', icon: 'returns', desc: tt("مرتجعات المبيعات والمشتريات، فحص الجهاز، وبطاقة كفالة برقم IMEI.") },
  { to: '/warranty', label: tt("استعلام الضمان"), permission: 'returns.view', icon: 'warranty', desc: tt("برقم هاتف العميل أو IMEI / السيريال: تاريخ الشراء، الفرع، الكاشير، مدة الضمان وحالته بدون الفاتورة الورقية.") },
  { to: '/shifts', label: tt("الورديات والصندوق"), permission: 'cash.open_close|cash.view_all', icon: 'shifts', desc: tt("فتح وإغلاق الوردية، الكاش المتوقع والمعدود، العجز والزيادة ومراجعة المدير.") },
  { to: '/app-orders', label: tt("طلبات التطبيق"), permission: 'orders.manage', icon: 'orders', desc: tt("استقبال طلبات تطبيق المتجر وحجز الأجهزة ثم قبولها كفاتورة.") },
  { to: '/audit', label: tt("سجل الرقابة"), permission: 'audit.view', icon: 'audit', desc: tt("سجل رقابة لكل عملية: من غيّر ماذا ومتى.") },
  { to: '/settings', label: tt("الإعدادات"), permission: 'settings.manage', icon: 'settings', desc: tt("العملة والطباعة والواتساب، النسخ الاحتياطي والاسترجاع، وتحديث النظام من الداخل.") },
  { to: '/license-admin', label: tt("التراخيص"), permission: 'licenses.manage', icon: 'license', desc: tt("إدارة تراخيص النظام وتجديدها وإيقافها.") },
];

/** The four jobs of the shop, in the order of a working day. */
export const GROUPS: { key: IconGroup; label: string }[] = [
  { key: 'sell', label: tt("البيع") }, { key: 'stock', label: tt("المخزون") }, { key: 'deal', label: tt("العملاء والموردين") }, { key: 'admin', label: tt("الإدارة") },
];
const ORDER: AppIconId[] = ['pos', 'sales', 'shifts', 'returns', 'warranty', 'orders', 'products', 'used', 'stocktake', 'branches', 'repairs', 'customers', 'suppliers', 'purchases', 'reports', 'users', 'audit', 'settings', 'license'];

export function grouped(apps: AppTile[]): { key: IconGroup; label: string; apps: AppTile[] }[] {
  return GROUPS.map((g) => ({ ...g, apps: apps.filter((a) => ICON_GROUP[a.icon] === g.key).sort((a, b) => ORDER.indexOf(a.icon) - ORDER.indexOf(b.icon)) })).filter((g) => g.apps.length);
}
