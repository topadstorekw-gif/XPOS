import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';

import 'core/license.dart';
import 'core/session.dart';
import 'core/theme.dart';
import 'layouts/common.dart';
import 'layouts/l1_grid.dart';
import 'layouts/l2_scanner_pos.dart';
import 'layouts/l3_kpis.dart';
import 'layouts/l4_tiles_quick.dart';
import 'layouts/l5_split.dart';
import 'layouts/l6_alerts.dart';
import 'screens/lock_screen.dart';

/// Layout preview: ?layout=1..6&role=manager|cashier&lock=1 (web), or the switcher button.
void main() {
  final q = Uri.base.queryParameters;
  final layout = int.tryParse(q['layout'] ?? '') ?? 1;
  final cashier = q['role'] == 'cashier';
  if (q['lock'] == '1') license.lock('license_suspended');
  runApp(XposApp(layout: layout.clamp(1, 6), cashier: cashier, showSwitcher: q['clean'] != '1'));
}

const layoutNames = {
  1: 'Odoo-Amazon Grid',
  2: 'Scanner-First POS',
  3: 'Manager KPIs + RBAC',
  4: 'Tile Cards + Quick Add',
  5: 'Split Responsive',
  6: 'Alerts & Operations',
};

class XposApp extends StatefulWidget {
  final int layout;
  final bool cashier;
  final bool showSwitcher;
  const XposApp({super.key, this.layout = 1, this.cashier = false, this.showSwitcher = true});
  @override
  State<XposApp> createState() => _XposAppState();
}

class _XposAppState extends State<XposApp> {
  late int _layout = widget.layout;
  late bool _cashier = widget.cashier;

  @override
  Widget build(BuildContext context) => MaterialApp(
        title: 'XPOS',
        debugShowCheckedModeBanner: false,
        theme: XTheme.light(),
        locale: const Locale('ar'),
        supportedLocales: const [Locale('ar'), Locale('en')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        builder: (context, child) => Directionality(
          textDirection: TextDirection.rtl,
          child: LicenseGate(onRecheck: () async {}, child: child!),
        ),
        home: Builder(builder: (context) {
          final x = LayoutCtx(context, _cashier ? DemoSessions.cashier : DemoSessions.manager);
          final page = switch (_layout) {
            2 => ScannerPosLayout(x),
            3 => KpiLayout(x),
            4 => TilesQuickLayout(x),
            5 => SplitLayout(x),
            6 => AlertsLayout(x),
            _ => GridLayout(x),
          };
          if (!widget.showSwitcher) return page;
          return Stack(children: [
            KeyedSubtree(key: ValueKey('$_layout-$_cashier'), child: page),
            PositionedDirectional(
              start: 12,
              bottom: _layout == 2 || _layout == 5 ? 150 : 16,
              child: FloatingActionButton.small(
                heroTag: 'switch',
                backgroundColor: XTheme.orange,
                foregroundColor: XTheme.ink,
                onPressed: () => _pick(context),
                child: const Icon(Icons.dashboard_customize),
              ),
            ),
          ]);
        }),
      );

  Future<void> _pick(BuildContext context) => showModalBottomSheet(
        context: context,
        builder: (_) => SafeArea(
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            SwitchListTile(
              title: const Text('عرض كاشير'),
              value: _cashier,
              onChanged: (v) {
                setState(() => _cashier = v);
                Navigator.pop(context);
              },
            ),
            SwitchListTile(
              title: const Text('محاكاة إيقاف الترخيص (423)'),
              value: license.locked,
              onChanged: (v) {
                v ? license.lock('license_suspended') : license.unlock();
                Navigator.pop(context);
              },
            ),
            const Divider(),
            for (final e in layoutNames.entries)
              ListTile(
                leading: CircleAvatar(child: Text('${e.key}')),
                title: Text(e.value),
                selected: e.key == _layout,
                onTap: () {
                  setState(() => _layout = e.key);
                  Navigator.pop(context);
                },
              ),
          ]),
        ),
      );
}
