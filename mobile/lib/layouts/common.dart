import 'package:flutter/material.dart';

import '../core/demo_data.dart';
import '../core/modules.dart';
import '../core/session.dart';
import '../core/theme.dart';
import '../screens/module_screen.dart';
import '../screens/scanner_screen.dart';

/// Everything a layout needs: who is signed in and how to open things.
class LayoutCtx {
  final BuildContext context;
  final Session session;
  LayoutCtx(this.context, this.session);

  List<AppModule> get mods => modulesFor(session);
  List<QuickAction> get actions => actionsFor(session);
  List<DemoAlert> get alerts => DemoData.alerts.where((a) => session.can(a.permission)).toList();

  /// Alert counts shown as badges on the matching tile.
  Map<String, int> get badges => {
        for (final a in alerts) _alertModule[a.key]!: a.count,
        'notifications': alerts.fold(0, (s, a) => s + a.count),
      };

  static const _alertModule = {
    'low_stock': 'inventory',
    'supplier_due': 'suppliers',
    'transfers': 'transfers',
    'app_orders': 'app_orders',
    'shifts': 'shifts',
  };

  void open(AppModule m) => ModuleScreen.open(context, m, session);

  Future<void> scan(ScanMode mode) async {
    final code = await ScannerScreen.open(context, mode);
    if (code != null && context.mounted) {
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('تمت القراءة: $code')));
    }
  }

  void runAction(QuickAction a) => scan(switch (a.id) {
        'new_product' => ScanMode.newProduct,
        'purchase' => ScanMode.purchase,
        'transfer' => ScanMode.transfer,
        'return' => ScanMode.returnItem,
        'warranty' => ScanMode.warranty,
        _ => ScanMode.sale,
      });
}

/// Navy app bar: logo, branch, user, bell with total alerts.
PreferredSizeWidget xAppBar(LayoutCtx x, {String? title, List<Widget> extra = const []}) {
  final total = x.badges['notifications'] ?? 0;
  final s = x.session;
  return AppBar(
    titleSpacing: 12,
    title: Row(children: [
      const Text('XPOS', style: TextStyle(fontWeight: FontWeight.w900, color: XTheme.orange, fontSize: 22)),
      const SizedBox(width: 10),
      Flexible(
        child: Text(
          title ?? (s.allBranches ? 'كل الفروع' : (s.branchName ?? '')),
          overflow: TextOverflow.ellipsis,
          style: const TextStyle(fontSize: 14, fontWeight: FontWeight.w700),
        ),
      ),
    ]),
    actions: [
      ...extra,
      IconButton(
        tooltip: 'التنبيهات',
        onPressed: () => x.open(modules.firstWhere((m) => m.id == 'notifications')),
        icon: Badge(
          isLabelVisible: total > 0,
          backgroundColor: XTheme.danger,
          label: Text('$total', style: const TextStyle(fontWeight: FontWeight.w800)),
          child: const Icon(Icons.notifications_none, size: 28),
        ),
      ),
      Padding(
        padding: const EdgeInsetsDirectional.only(end: 10),
        child: CircleAvatar(
          radius: 16,
          backgroundColor: XTheme.orange,
          child:
              Text(s.userName.characters.first, style: const TextStyle(color: XTheme.ink, fontWeight: FontWeight.w900)),
        ),
      ),
    ],
  );
}

/// Role line under the bar: name, role, branch (cashier = one branch only).
class RoleStrip extends StatelessWidget {
  final Session s;
  const RoleStrip(this.s, {super.key});
  @override
  Widget build(BuildContext context) => Container(
        width: double.infinity,
        color: XTheme.navy2,
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
        child: Text(
          'مرحباً ${s.userName} · ${s.roleName}${s.allBranches ? ' · كل الفروع' : ' · ${s.branchName}'}',
          style: const TextStyle(color: Colors.white, fontSize: 13, fontWeight: FontWeight.w600),
        ),
      );
}
