import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:xpos_mobile/core/imei.dart';
import 'package:xpos_mobile/core/license.dart';
import 'package:xpos_mobile/core/modules.dart';
import 'package:xpos_mobile/core/session.dart';
import 'package:xpos_mobile/main.dart';
import 'package:xpos_mobile/widgets/module_tile.dart';

void main() {
  test('cashier sees only RBAC modules, no money', () {
    final c = DemoSessions.cashier;
    final ids = modulesFor(c).map((m) => m.id).toSet();
    expect(ids.containsAll({'pos', 'sales', 'products', 'returns', 'shifts', 'app_orders', 'notifications'}), isTrue);
    for (final hidden in ['reports', 'purchases', 'suppliers', 'users', 'audit', 'license', 'expenses', 'branches']) {
      expect(ids.contains(hidden), isFalse, reason: hidden);
    }
    expect(c.seesMoney, isFalse);
    expect(c.seesCost, isFalse);
  });

  test('manager sees all modules', () {
    expect(modulesFor(DemoSessions.manager).length, modules.length);
  });

  test('balanced columns leave fewest gaps', () {
    expect(balancedColumns(366, 18, 104, 168, 10), 3); // manager phone: 6 full rows
    expect(balancedColumns(928, 15, 104, 168, 10), 8); // 15 tiles: 8 + 7, one gap only
    expect(balancedColumns(928, 7, 104, 168, 10), 7); // cashier on wide screen: one row
  });

  test('IMEI Luhn', () {
    expect(isValidImei('356938035643809'), isTrue);
    expect(isValidImei('356938035643808'), isFalse);
    expect(isValidImei('12345'), isFalse);
  });

  for (var l = 1; l <= 6; l++) {
    for (final cashier in [false, true]) {
      testWidgets('layout $l cashier=$cashier renders', (t) async {
        t.view.physicalSize = const Size(390 * 3, 844 * 3);
        t.view.devicePixelRatio = 3;
        addTearDown(t.view.reset);
        await t.pumpWidget(XposApp(layout: l, cashier: cashier, showSwitcher: false));
        await t.pump();
        expect(t.takeException(), isNull);
        if (cashier) {
          expect(find.text('ربح اليوم'), findsNothing);
          expect(find.text('التقارير المالية'), findsNothing);
        }
      });
    }
  }

  testWidgets('kill-switch shows lock screen, no data action', (t) async {
    license.lock('license_suspended');
    addTearDown(license.unlock);
    await t.pumpWidget(const XposApp(layout: 1, showSwitcher: false));
    await t.pump();
    expect(find.text('النظام متوقف مؤقتاً'), findsOneWidget);
    expect(find.textContaining('لم يُحذف شيء'), findsOneWidget);
  });

  testWidgets('tablet uses side rail in split layout', (t) async {
    t.view.physicalSize = const Size(1180, 820);
    t.view.devicePixelRatio = 1;
    addTearDown(t.view.reset);
    await t.pumpWidget(const XposApp(layout: 5, showSwitcher: false));
    await t.pump();
    expect(find.byType(NavigationRail), findsOneWidget);
    expect(find.byType(NavigationBar), findsNothing);
  });
}
