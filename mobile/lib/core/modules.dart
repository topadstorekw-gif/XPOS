import 'package:flutter/material.dart';

import 'session.dart';

/// One tile per module, same permissions and pages as the web launcher. "a|b" = any.
/// [route] is the page of the system opened inside the app; null = native screen.
class AppModule {
  final String id;
  final String label;
  final IconData icon;
  final Color color;
  final String permission;
  final String? route;

  const AppModule(this.id, this.label, this.icon, this.color, this.permission, this.route);
}

const modules = <AppModule>[
  AppModule('pos', 'نقطة البيع', Icons.point_of_sale, Color(0xFFE47911), 'sales.create', '/pos'),
  AppModule('sales', 'المبيعات', Icons.receipt_long_outlined, Color(0xFF007185), 'sales.view', '/sales'),
  AppModule(
      'products', 'المنتجات والمخزون', Icons.inventory_2_outlined, Color(0xFF067D62), 'products.view', '/products'),
  AppModule('used', 'قسم المستعمل', Icons.smartphone, Color(0xFF8A3B00), 'used.view', '/used'),
  AppModule('stocktake', 'الجرد', Icons.fact_check_outlined, Color(0xFF0B5563), 'stocktake.view', '/stocktakes'),
  AppModule('repairs', 'قسم الصيانة', Icons.build_outlined, Color(0xFF6B4F00), 'repairs.view', '/repairs'),
  AppModule('customers', 'العملاء', Icons.groups_outlined, Color(0xFF5A3E9B), 'customers.view', '/customers'),
  AppModule('suppliers', 'الموردين', Icons.local_shipping_outlined, Color(0xFF8C4B00), 'suppliers.view', '/suppliers'),
  AppModule('purchases', 'المشتريات', Icons.shopping_cart_outlined, Color(0xFFB12704), 'purchases.view', '/purchases'),
  AppModule('branches', 'الفروع ونقل المخزون', Icons.store_mall_directory_outlined, Color(0xFF146EB4), 'branches.view',
      '/branches'),
  AppModule(
      'users', 'المستخدمون والصلاحيات', Icons.admin_panel_settings_outlined, Color(0xFF37475A), 'users.view', '/users'),
  AppModule('reports', 'التقارير والمصاريف', Icons.bar_chart, Color(0xFF1B7F3B), 'reports.profit|reports.capital',
      '/reports'),
  AppModule(
      'returns', 'المرتجعات والكفالة', Icons.assignment_return_outlined, Color(0xFFC45500), 'returns.view', '/returns'),
  AppModule('warranty', 'استعلام الضمان', Icons.verified_outlined, Color(0xFF1B6E3A), 'returns.view', '/warranty'),
  AppModule(
      'shifts', 'الورديات والصندوق', Icons.schedule, Color(0xFF0F6E6E), 'cash.open_close|cash.view_all', '/shifts'),
  AppModule(
      'app_orders', 'طلبات التطبيق', Icons.shopping_bag_outlined, Color(0xFF7B3F00), 'orders.manage', '/app-orders'),
  AppModule('notifications', 'التنبيهات', Icons.notifications_none, Color(0xFFB7791F), '', null),
  AppModule('audit', 'سجل الرقابة', Icons.policy_outlined, Color(0xFF4A4F57), 'audit.view', '/audit'),
  AppModule('settings', 'الإعدادات', Icons.settings_outlined, Color(0xFF565959), 'settings.manage', '/settings'),
  AppModule(
      'license', 'التراخيص', Icons.verified_user_outlined, Color(0xFF232F3E), 'licenses.manage', '/license-admin'),
];

/// Only the modules this user may open.
List<AppModule> modulesFor(Session s) => modules.where((m) => s.can(m.permission)).toList();

AppModule moduleById(String id) => modules.firstWhere((m) => m.id == id);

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
