import 'session.dart';

/// The four jobs of the shop, in the order of a working day (same groups as the web app).
enum ModuleGroup {
  sell('البيع'),
  stock('المخزون'),
  deal('العملاء والموردين'),
  admin('الإدارة');

  final String label;
  const ModuleGroup(this.label);
}

/// One tile per module, same permissions and pages as the web launcher. "a|b" = any.
/// [route] is the page of the system opened inside the app; null = native screen.
/// [icon] is the picture in assets/icons, drawn by scripts/app-icons.cjs from the web icons.
class AppModule {
  final String id;
  final String label;
  final String icon;
  final ModuleGroup group;
  final String permission;
  final String? route;

  const AppModule(this.id, this.label, this.icon, this.group, this.permission, this.route);
}

const modules = <AppModule>[
  AppModule('pos', 'نقطة البيع', 'pos', ModuleGroup.sell, 'sales.create', '/pos'),
  AppModule('sales', 'المبيعات', 'sales', ModuleGroup.sell, 'sales.view', '/sales'),
  AppModule('shifts', 'الورديات والصندوق', 'shifts', ModuleGroup.sell, 'cash.open_close|cash.view_all', '/shifts'),
  AppModule('returns', 'المرتجعات والكفالة', 'returns', ModuleGroup.sell, 'returns.view', '/returns'),
  AppModule('warranty', 'استعلام الضمان', 'warranty', ModuleGroup.sell, 'returns.view', '/warranty'),
  AppModule('app_orders', 'طلبات التطبيق', 'orders', ModuleGroup.sell, 'orders.manage', '/app-orders'),
  AppModule('products', 'المنتجات', 'products', ModuleGroup.stock, 'products.view', '/products'),
  AppModule('used', 'قسم المستعمل', 'used', ModuleGroup.stock, 'used.view', '/used'),
  AppModule('stocktake', 'الجرد', 'stocktake', ModuleGroup.stock, 'stocktake.view', '/stocktakes'),
  AppModule('branches', 'الفروع', 'branches', ModuleGroup.stock, 'branches.view', '/branches'),
  AppModule('repairs', 'قسم الصيانة', 'repairs', ModuleGroup.deal, 'repairs.view', '/repairs'),
  AppModule('customers', 'العملاء', 'customers', ModuleGroup.deal, 'customers.view', '/customers'),
  AppModule('suppliers', 'الموردين', 'suppliers', ModuleGroup.deal, 'suppliers.view', '/suppliers'),
  AppModule('purchases', 'المشتريات', 'purchases', ModuleGroup.deal, 'purchases.view', '/purchases'),
  AppModule('reports', 'التقارير المالية', 'reports', ModuleGroup.admin, 'reports.profit|reports.capital', '/reports'),
  AppModule('users', 'المستخدمون والصلاحيات', 'users', ModuleGroup.admin, 'users.view', '/users'),
  AppModule('audit', 'سجل الرقابة', 'audit', ModuleGroup.admin, 'audit.view', '/audit'),
  AppModule('settings', 'الإعدادات', 'settings', ModuleGroup.admin, 'settings.manage', '/settings'),
  AppModule('license', 'التراخيص', 'license', ModuleGroup.admin, 'licenses.manage', '/license-admin'),
  AppModule('notifications', 'التنبيهات', 'bell', ModuleGroup.admin, '', null),
];

/// Only the modules this user may open.
List<AppModule> modulesFor(Session s) => modules.where((m) => s.can(m.permission)).toList();

AppModule moduleById(String id) => modules.firstWhere((m) => m.id == id);

/// The module a page of the system belongs to ("/products?stock=low" → products), if this user may open it.
AppModule? moduleForLink(String link, Session s) {
  final path = Uri.tryParse(link)?.path ?? '';
  for (final m in modulesFor(s)) {
    if (m.route != null && (path == m.route || path.startsWith('${m.route}/'))) return m;
  }
  return null;
}

/// Notification type → tile that gets the badge.
const alertModule = {
  'low_stock': 'products',
  'supplier_due': 'suppliers',
  'transfers': 'branches',
  'app_orders': 'app_orders',
  'shifts': 'shifts',
  'cost_change': 'products',
  'fraud_cart_removals': 'audit',
  'fraud_voids': 'audit',
  'manager_override': 'audit',
  'no_sale_drawer': 'shifts',
};
