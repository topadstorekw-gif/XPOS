import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:xpos_mobile/core/i18n.dart';
import 'package:xpos_mobile/core/imei.dart';
import 'package:xpos_mobile/core/license.dart';
import 'package:xpos_mobile/core/media_cache.dart';
import 'package:xpos_mobile/core/modules.dart';
import 'package:xpos_mobile/core/session.dart';
import 'package:xpos_mobile/main.dart';
import 'package:xpos_mobile/widgets/module_tile.dart';

Session _session(List<String> perms) => Session({
      'token': 't',
      'user': {'name': 'سالم'},
      'role': {'name': 'كاشير'},
      'branch': {'name': 'الفرع الرئيسي'},
      'all_branches': false,
      'permissions': {for (final p in perms) p: true},
    });

final _cashier =
    _session(['sales.create', 'sales.view', 'products.view', 'returns.view', 'cash.open_close', 'app_orders.view']);
final _manager = _session([
  for (final m in modules) ...m.permission.split('|').where((p) => p.isNotEmpty),
]);

void main() {
  test('cashier sees only RBAC modules', () {
    final ids = modulesFor(_cashier).map((m) => m.id).toSet();
    expect(ids.containsAll({'pos', 'products', 'returns', 'shifts', 'notifications'}), isTrue);
    for (final hidden in ['reports', 'purchases', 'suppliers', 'users', 'audit', 'license', 'branches']) {
      expect(ids.contains(hidden), isFalse, reason: hidden);
    }
  });

  test('manager sees all modules', () => expect(modulesFor(_manager).length, modules.length));

  test('home image URLs follow media_version', () {
    MediaCache.version = null;
    expect(MediaCache.url('/showcase/a.jpg'), '/showcase/a.jpg');
    MediaCache.version = 'abc123';
    expect(MediaCache.url('/showcase/a.jpg'), '/showcase/a.jpg?v=abc123');
    expect(MediaCache.url('/p.jpg?x=1'), '/p.jpg?x=1&v=abc123');
    MediaCache.version = null;
  });

  test('session refresh keeps token', () {
    final s = _cashier.refreshed({
      'user': {'name': 'x'}
    });
    expect(s.token, 't');
    expect(s.userName, 'x');
  });

  test('balanced columns leave fewest gaps', () {
    expect(balancedColumns(928, 15, 104, 168, 10), 8);
    expect(balancedColumns(928, 7, 104, 168, 10), 7);
  });

  test('IMEI Luhn', () {
    expect(isValidImei('356938035643809'), isTrue);
    expect(isValidImei('356938035643808'), isFalse);
  });

  testWidgets('login screen without session', (t) async {
    await t.pumpWidget(const XposApp(skipStartup: true));
    await t.pumpAndSettle();
    expect(find.text('تسجيل الدخول'), findsWidgets);
  });

  for (final c in [true, false]) {
    testWidgets('home renders cashier=$c', (t) async {
      t.view.physicalSize = const Size(1170, 2532);
      t.view.devicePixelRatio = 3;
      addTearDown(t.view.reset);
      await t.pumpWidget(XposApp(skipStartup: true, initialSession: c ? _cashier : _manager));
      await t.pumpAndSettle();
      expect(find.text('XPOS'), findsOneWidget);
      expect(find.text('التطبيقات'), findsOneWidget);
      expect(find.byType(ModuleTile), findsNWidgets(modulesFor(c ? _cashier : _manager).length));
      expect(t.takeException(), isNull);
    });
  }

  testWidgets('license lock covers the app', (t) async {
    await t.pumpWidget(XposApp(skipStartup: true, initialSession: _cashier));
    license.lock('expired');
    await t.pumpAndSettle();
    expect(find.textContaining('بياناتك'), findsWidgets);
    license.unlock();
  });

  testWidgets('English switches texts and direction (LTR), Arabic stays the default', (t) async {
    expect(I18n.lang, 'ar');
    expect(tr('التطبيقات'), 'التطبيقات');
    await t.pumpWidget(XposApp(skipStartup: true, initialSession: _manager));
    await t.pumpAndSettle();
    expect(Directionality.of(t.element(find.text('التطبيقات'))), TextDirection.rtl);

    I18n.current.value = 'en';
    await t.pumpAndSettle();
    expect(find.text('Apps'), findsOneWidget);
    expect(find.text('Point of sale'), findsOneWidget);
    expect(Directionality.of(t.element(find.text('Apps'))), TextDirection.ltr);
    expect(tr('الكفالة سارية · باقي {0} يوم', [5]), 'Warranty valid · 5 days left');
    for (final m in modules) {
      expect(enTexts.containsKey(m.label), isTrue, reason: 'no English label for ${m.id}');
    }
    I18n.current.value = 'ar';
    await t.pumpAndSettle();
  });
}
