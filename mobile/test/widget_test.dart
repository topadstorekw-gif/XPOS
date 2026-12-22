import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:xpos_mobile/core/i18n.dart';
import 'package:xpos_mobile/core/imei.dart';
import 'package:xpos_mobile/core/license.dart';
import 'package:xpos_mobile/core/media_cache.dart';
import 'package:xpos_mobile/core/modules.dart';
import 'package:xpos_mobile/core/money.dart';
import 'package:xpos_mobile/core/session.dart';
import 'package:xpos_mobile/core/theme.dart';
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

/// GET /home as the server answers it.
final _home = <String, dynamic>{
  'date': '2026-12-22',
  'today': {
    'net_sales': 716,
    'returns': 12.5,
    'invoices': 16,
    'yesterday_same_time': 885,
    'hour': 14,
    'hours': [
      for (var h = 10; h < 22; h++) {'hour': h, 'today': h < 14 ? h * 10 : 0, 'yesterday': h * 12}
    ],
    'methods': [
      {'method': 'cash', 'label': 'كاش', 'total': 215.8},
      {'method': 'knet', 'label': 'كي نت', 'total': 500.2},
    ],
  },
  'shift': {'open': true, 'opened_at': '2026-12-22T06:00:00Z'},
  'attention': [
    for (var i = 0; i < 5; i++)
      {'key': 'k$i', 'icon': 'products', 'severity': i == 0 ? 'danger' : 'info', 'title': 'منتجات تحتاج إعادة طلب: $i', 'body': 'نفد: باور بانك 20000 أنكر', 'link': '/products?stock=low'},
  ],
};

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

  test('every module has its picture, the management ones also for dark pages', () {
    for (final m in modules) {
      expect(File('assets/icons/${m.icon}.png').existsSync(), isTrue, reason: m.icon);
      if (m.group == ModuleGroup.admin) {
        expect(File('assets/icons/${m.icon}-dark.png').existsSync(), isTrue, reason: '${m.icon} dark');
      }
    }
  });

  test('every text on the native screens has an English one', () {
    final key = RegExp(r"tr\(\s*'((?:[^'\\]|\\.)*)'");
    for (final f in Directory('lib').listSync(recursive: true).whereType<File>().where((f) => f.path.endsWith('.dart'))) {
      if (f.path.endsWith('i18n.dart')) continue;
      for (final m in key.allMatches(f.readAsStringSync())) {
        if (m[1]!.contains(r'$')) continue;
        expect(enTexts.containsKey(m[1]), isTrue, reason: '${f.path}: ${m[1]}');
      }
    }
    for (final g in ModuleGroup.values) {
      expect(enTexts.containsKey(g.label), isTrue, reason: g.label);
    }
  });

  test('amounts: thousands, decimals, minus', () {
    expect(Money.amount(1234567.5), '1,234,567.500');
    expect(Money.amount(-0.25), '-0.250');
    expect(Money.amount(716), '716.000');
  });

  test('a link opens the module it belongs to, by permission', () {
    expect(moduleForLink('/products?stock=low', _manager)?.id, 'products');
    expect(moduleForLink('/customers/5', _manager)?.id, 'customers');
    expect(moduleForLink('/suppliers', _cashier), isNull);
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
      expect(find.text('البيع'), findsOneWidget);
      expect(find.byType(ModuleTile), findsNWidgets(modulesFor(c ? _cashier : _manager).length));
      expect(t.takeException(), isNull);
    });
  }

  // phones, small phones, tablets: nothing overflows, by day and by night, in both languages
  for (final size in const [Size(320, 568), Size(390, 844), Size(820, 1180), Size(1180, 820)]) {
    for (final look in ['light', 'dark']) {
      testWidgets('home with sales ${size.width.toInt()} $look', (t) async {
        t.view.physicalSize = size;
        t.view.devicePixelRatio = 1;
        addTearDown(t.view.reset);
        t.platformDispatcher.textScaleFactorTestValue = look == 'dark' ? 2 : 1; // clamped to 1.3 by the app
        addTearDown(t.platformDispatcher.clearTextScaleFactorTestValue);
        ThemeChoice.current.value = look;
        addTearDown(() => ThemeChoice.current.value = 'auto');
        await t.pumpWidget(XposApp(skipStartup: true, initialSession: _manager, initialHome: _home));
        await t.pumpAndSettle();
        final wide = size.width >= 900;
        expect(Theme.of(t.element(find.text('716.000'))).brightness, look == 'dark' ? Brightness.dark : Brightness.light);
        expect(find.text('يحتاج انتباهك'), findsOneWidget);
        expect(find.text('المزيد'), wide ? findsNothing : findsOneWidget);
        I18n.current.value = 'en';
        await t.pumpAndSettle();
        expect(find.text('Needs your attention'), findsOneWidget);
        await t.tap(find.text('س'));
        await t.pumpAndSettle();
        expect(find.text('Appearance'), findsOneWidget);
        I18n.current.value = 'ar';
        await t.pumpAndSettle();
        expect(find.text('المظهر'), findsOneWidget);
        expect(t.takeException(), isNull);
      });
    }
  }

  testWidgets('login and lock fit a small phone', (t) async {
    t.view.physicalSize = const Size(320, 568);
    t.view.devicePixelRatio = 1;
    addTearDown(t.view.reset);
    await t.pumpWidget(const XposApp(skipStartup: true));
    await t.pumpAndSettle();
    expect(t.takeException(), isNull);
    license.lock('license_expired');
    await t.pumpAndSettle();
    expect(t.takeException(), isNull);
    license.unlock();
  });

  testWidgets('license lock covers the app', (t) async {
    await t.pumpWidget(XposApp(skipStartup: true, initialSession: _cashier));
    license.lock('expired');
    await t.pumpAndSettle();
    expect(find.textContaining('بياناتك'), findsWidgets);
    license.unlock();
  });

  testWidgets('English switches texts and direction (LTR), Arabic stays the default', (t) async {
    expect(I18n.lang, 'ar');
    expect(tr('المخزون'), 'المخزون');
    await t.pumpWidget(XposApp(skipStartup: true, initialSession: _manager));
    await t.pumpAndSettle();
    expect(Directionality.of(t.element(find.text('المخزون'))), TextDirection.rtl);

    I18n.current.value = 'en';
    await t.pumpAndSettle();
    expect(find.text('Inventory'), findsOneWidget);
    expect(find.text('Point of sale'), findsOneWidget);
    expect(Directionality.of(t.element(find.text('Inventory'))), TextDirection.ltr);
    expect(tr('الكفالة سارية · باقي {0} يوم', [5]), 'Warranty valid · 5 days left');
    for (final m in modules) {
      expect(enTexts.containsKey(m.label), isTrue, reason: 'no English label for ${m.id}');
    }
    I18n.current.value = 'ar';
    await t.pumpAndSettle();
  });
}
