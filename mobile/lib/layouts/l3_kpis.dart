import 'package:flutter/material.dart';

import '../core/demo_data.dart';
import '../widgets/kpi_card.dart';
import '../widgets/module_tile.dart';
import '../widgets/scan_bar.dart';
import '../widgets/section_title.dart';
import 'common.dart';

/// 3) Manager KPIs + RBAC: money cards only for those with reports.profit/capital; cashier sees own-shift figures.
class KpiLayout extends StatelessWidget {
  final LayoutCtx x;
  const KpiLayout(this.x, {super.key});

  @override
  Widget build(BuildContext context) {
    final s = x.session;
    final cards = <Widget>[
      if (s.can('reports.capital'))
        KpiCard(
            label: 'رأس المال (المخزون)',
            value: kwd(DemoData.capital),
            icon: Icons.account_balance,
            color: Color(0xFF146EB4)),
      if (s.can('reports.profit')) ...[
        KpiCard(
            label: 'ربح اليوم',
            value: kwd(DemoData.profitToday),
            icon: Icons.trending_up,
            color: const Color(0xFF067D62)),
        KpiCard(
            label: 'ربح الشهر', value: kwd(DemoData.profitMonth), icon: Icons.insights, color: const Color(0xFF1B7F3B)),
      ],
      if (s.can('expenses.view'))
        KpiCard(
            label: 'مصاريف الشهر',
            value: kwd(DemoData.expensesMonth),
            icon: Icons.payments_outlined,
            color: const Color(0xFFB12704)),
      // Cashier: no capital, cost or profit. Only today's sales on own branch and shift.
      if (!s.seesMoney) ...[
        KpiCard(
            label: 'مبيعاتي اليوم',
            value: kwd(DemoData.salesToday),
            icon: Icons.point_of_sale,
            color: const Color(0xFFE47911)),
        const KpiCard(
            label: 'عدد الفواتير', value: '${DemoData.invoicesToday}', icon: Icons.receipt, color: Color(0xFF007185)),
        const KpiCard(label: 'الوردية', value: 'مفتوحة', icon: Icons.lock_open, color: Color(0xFF0F6E6E)),
      ],
    ];
    return Scaffold(
      appBar: xAppBar(x),
      body: ListView(padding: const EdgeInsets.all(12), children: [
        ScanBar(onCode: (_) {}),
        SectionTitle(s.seesMoney ? 'المؤشرات المالية' : 'ملخص ورديتي'),
        LayoutBuilder(builder: (_, c) {
          final cols = c.maxWidth > 700 ? 4 : 2;
          final w = (c.maxWidth - (cols - 1) * 10) / cols;
          return Wrap(
              spacing: 10, runSpacing: 10, children: [for (final k in cards) SizedBox(width: w, height: 80, child: k)]);
        }),
        const SectionTitle('التطبيقات'),
        ModuleGrid(items: x.mods, badges: x.badges, onOpen: x.open),
      ]),
    );
  }
}
