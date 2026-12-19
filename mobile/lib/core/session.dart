/// Signed-in user as returned by POST /auth/login (token + profile).
/// The UI never decides access by role name: only by the permission map.
class Session {
  final String token;
  final String userName;
  final String roleSlug;
  final String roleName;
  final String? branchName;
  final bool allBranches;
  final Map<String, bool> permissions;

  const Session({
    required this.token,
    required this.userName,
    required this.roleSlug,
    required this.roleName,
    required this.branchName,
    required this.allBranches,
    required this.permissions,
  });

  /// "a|b" = any of them; empty = every signed-in user.
  bool can(String permission) => permission.isEmpty || permission.split('|').any((p) => permissions[p] == true);

  /// Capital, profit and expense figures (hidden for the cashier).
  bool get seesMoney => can('reports.profit|reports.capital');

  /// Purchase price of products.
  bool get seesCost => can('products.view_cost');

  factory Session.fromJson(Map<String, dynamic> j) {
    final role = (j['role'] as Map?) ?? const {};
    final branch = j['branch'] as Map?;
    final perms = (j['permissions'] as Map?) ?? const {};
    return Session(
      token: j['token'] as String? ?? '',
      userName: (j['user'] as Map?)?['name'] as String? ?? '',
      roleSlug: role['slug'] as String? ?? '',
      roleName: role['name'] as String? ?? '',
      branchName: branch?['name'] as String?,
      allBranches: j['all_branches'] == true,
      permissions: perms.map((k, v) => MapEntry(k as String, v == true)),
    );
  }
}

/// Demo sessions for the layout preview (same keys as backend/config/permissions.php).
class DemoSessions {
  static const _all = [
    'sales.create',
    'sales.view',
    'sales.hold',
    'sales.discount',
    'sales.credit',
    'sales.void',
    'products.view',
    'products.create',
    'products.update',
    'products.view_cost',
    'inventory.view',
    'inventory.adjust',
    'imei.view',
    'transfers.view',
    'transfers.create',
    'transfers.process',
    'suppliers.view',
    'suppliers.manage',
    'purchases.view',
    'purchases.create',
    'customers.view',
    'returns.view',
    'returns.sales',
    'returns.purchases',
    'cash.open_close',
    'cash.view_all',
    'cash.review',
    'expenses.view',
    'expenses.manage',
    'reports.sales',
    'reports.profit',
    'reports.capital',
    'reports.inventory',
    'branches.view',
    'users.view',
    'users.manage',
    'orders.manage',
    'audit.view',
    'settings.manage',
    'licenses.manage',
  ];

  static const _cashier = [
    'sales.create',
    'sales.view',
    'sales.hold',
    'products.view',
    'imei.view',
    'customers.view',
    'returns.view',
    'cash.open_close',
    'orders.manage',
    'receipts.create',
  ];

  static final manager = Session(
    token: 'demo',
    userName: 'أحمد',
    roleSlug: 'owner',
    roleName: 'مدير الشركة',
    branchName: null,
    allBranches: true,
    permissions: {for (final p in _all) p: true},
  );

  static final cashier = Session(
    token: 'demo',
    userName: 'سارة',
    roleSlug: 'cashier',
    roleName: 'كاشير',
    branchName: 'فرع حولي',
    allBranches: false,
    permissions: {for (final p in _cashier) p: true},
  );
}
