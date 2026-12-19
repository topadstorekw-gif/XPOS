import 'package:flutter/material.dart';

import 'session.dart';

/// One tile per module. [permission] uses the backend keys; "a|b" = any.
class AppModule {
  final String id;
  final String label;
  final IconData icon;
  final Color color;
  final String permission;

  const AppModule(this.id, this.label, this.icon, this.color, this.permission);
}

const modules = <AppModule>[
  AppModule('dashboard', 'لوحة التحكم', Icons.space_dashboard_outlined, Color(0xFF146EB4), 'reports.sales'),
  AppModule('pos', 'نقطة البيع', Icons.point_of_sale, Color(0xFFE47911), 'sales.create'),
  AppModule('products', 'المنتجات', Icons.inventory_2_outlined, Color(0xFF067D62), 'products.view'),
  AppModule('inventory', 'المخزون', Icons.warehouse_outlined, Color(0xFF0F6E6E), 'inventory.view'),
  AppModule('transfers', 'نقل المخزون', Icons.local_shipping_outlined, Color(0xFF5A3E9B), 'transfers.view'),
  AppModule('suppliers', 'الموردين', Icons.handshake_outlined, Color(0xFF8C4B00), 'suppliers.view'),
  AppModule('purchases', 'المشتريات', Icons.receipt_long_outlined, Color(0xFFB12704), 'purchases.view'),
  AppModule('sales', 'المبيعات', Icons.sell_outlined, Color(0xFF007185), 'sales.view'),
  AppModule('returns', 'المرتجعات والكفالة', Icons.assignment_return_outlined, Color(0xFFC45500), 'returns.view'),
  AppModule('shifts', 'الورديات', Icons.schedule, Color(0xFF0F6E6E), 'cash.open_close|cash.view_all'),
  AppModule('expenses', 'المصاريف', Icons.payments_outlined, Color(0xFF8A1C1C), 'expenses.view'),
  AppModule('reports', 'التقارير المالية', Icons.bar_chart, Color(0xFF1B7F3B), 'reports.profit|reports.capital'),
  AppModule('branches', 'الفروع', Icons.store_mall_directory_outlined, Color(0xFF146EB4), 'branches.view'),
  AppModule('users', 'المستخدمون والصلاحيات', Icons.admin_panel_settings_outlined, Color(0xFF37475A), 'users.view'),
  AppModule('app_orders', 'طلبات التطبيق', Icons.shopping_bag_outlined, Color(0xFF7B3F00), 'orders.manage'),
  AppModule('notifications', 'التنبيهات', Icons.notifications_none, Color(0xFFB7791F), ''),
  AppModule('audit', 'سجل الرقابة', Icons.policy_outlined, Color(0xFF4A4F57), 'audit.view'),
  AppModule('license', 'الترخيص', Icons.verified_user_outlined, Color(0xFF232F3E), 'licenses.manage'),
];

/// Only the modules this user may open.
List<AppModule> modulesFor(Session s) => modules.where((m) => s.can(m.permission)).toList();

/// Quick actions (camera first). Shown only with their permission.
class QuickAction {
  final String id;
  final String label;
  final IconData icon;
  final String permission;
  const QuickAction(this.id, this.label, this.icon, this.permission);
}

const quickActions = <QuickAction>[
  QuickAction('scan_sale', 'بيع بالباركود', Icons.qr_code_scanner, 'sales.create'),
  QuickAction('new_product', 'منتج جديد بالباركود', Icons.add_box_outlined, 'products.create'),
  QuickAction('purchase', 'فاتورة شراء', Icons.note_add_outlined, 'purchases.create'),
  QuickAction('transfer', 'نقل بالـ IMEI', Icons.swap_horiz, 'transfers.create'),
  QuickAction('return', 'مرتجع', Icons.undo, 'returns.sales'),
  QuickAction('warranty', 'فحص كفالة', Icons.verified_outlined, 'returns.view'),
  QuickAction('shift', 'الوردية', Icons.lock_clock, 'cash.open_close'),
];

List<QuickAction> actionsFor(Session s) => quickActions.where((a) => s.can(a.permission)).toList();
