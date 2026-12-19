import 'package:flutter/material.dart';

import '../core/modules.dart';
import '../widgets/alert_list.dart';
import '../widgets/module_tile.dart';
import '../widgets/scan_bar.dart';
import '../widgets/section_title.dart';
import 'common.dart';

/// 6) Alerts & Operations: the live feed (GET /notifications) above the icon grid.
class AlertsLayout extends StatelessWidget {
  final LayoutCtx x;
  const AlertsLayout(this.x, {super.key});

  static const _target = {
    'low_stock': 'inventory',
    'supplier_due': 'suppliers',
    'transfers': 'transfers',
    'app_orders': 'app_orders',
    'shifts': 'shifts',
  };

  @override
  Widget build(BuildContext context) {
    final alerts = x.alerts;
    return Scaffold(
      appBar: xAppBar(x),
      body: ListView(padding: const EdgeInsets.all(12), children: [
        ScanBar(onCode: (_) {}),
        SectionTitle('يحتاج انتباهك (${alerts.length})'),
        if (alerts.isEmpty)
          const Text('لا توجد تنبيهات', style: TextStyle(fontWeight: FontWeight.w700))
        else
          for (final a in alerts)
            Padding(
              padding: const EdgeInsets.only(bottom: 8),
              child: AlertRow(a, onTap: () => x.open(modules.firstWhere((m) => m.id == _target[a.key]))),
            ),
        const SectionTitle('التطبيقات'),
        ModuleGrid(items: x.mods, badges: x.badges, onOpen: x.open),
      ]),
    );
  }
}
